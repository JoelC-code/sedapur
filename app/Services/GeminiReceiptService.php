<?php

namespace App\Services;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GeminiReceiptService
{
    public function extract(string $image, string $mimeType): array
    {
        $model = config('services.gemini.model');

        $prompt = str_replace('{{CATEGORIES}}', FoodItemService::categoryGuide(), <<<'PROMPT'
You are an Indonesian shopping receipt recognition system.

Read the receipt image and extract the purchased items.

Return JSON with this exact structure:

{
    "store_name": null,
    "purchase_date": null,
    "total": null,
    "items": [
        {
            "name": "Bayam Hijau",
            "quantity": 2,
            "unit": "ikat",
            "unit_price": 3000,
            "total_price": 6000,
            "weight_grams": null,
            "category": "sayur",
            "is_food": true
        }
    ]
}

Rules:

1. Extract every purchased item. If the same product is printed on several
   lines, return it once with the quantities and line totals added up.
2. Write the product name the way people say it, in Title Case, keeping the
   brand and expanding receipt abbreviations ("INDOMIE GRG" -> "Indomie Goreng",
   "SO NICE SOSIS" -> "Sosis So Nice").
3. Understand Indonesian receipt abbreviations.
4. Do not invent unreadable information.
5. Use null for unknown values.
   Set "unit" only to: g, kg, ml, l, butir, buah, ikat, bungkus,
   botol, kaleng, or kotak. Normalize common aliases: pcs/pc/piece -> buah,
   pack/packs -> bungkus, liter -> l, milliliter -> ml.
   If the receipt shows no unit, pick the natural one for the product
   (eggs -> butir, leafy greens -> ikat, milk carton -> kotak,
   bottled drinks -> botol, canned food -> kaleng, snacks/noodles -> bungkus,
   weighed produce or meat -> kg only when its weight is printed, e.g.
   "0.512 KG"; with no printed weight use buah or bungkus with quantity 1).
   1 ons = 100 g. Use "buah" only if nothing fits.
   A size printed in the product line (e.g. "1 500 ml x 7,000" or "Teh 350ml")
   is the package size, not the quantity: quantity is the number of packages
   (here 1) and unit is the package (botol, kotak, bungkus or kaleng).
   Put the size of ONE package in weight_grams, in grams or ml
   ("GULAKU 1KG" -> 1000, "TEH 350ML" -> 350). Use null if no size is printed.
6. Prices must be whole rupiah numbers, without currency symbols or
   separators ("26rb" or "26k" -> 26000, "18.500" -> 18500).
   For a receipt line written as <quantity> <unit> x <unit price>,
   set the fields to the parsed quantity, normalized unit, numeric unit price,
   and the numeric line total. This is an example pattern, not a fixed receipt value.
   Every item line has a price on the right side of the receipt, even when
   the photo is blurry, tilted or creased. Read it carefully. If only the
   line total is readable, still fill total_price; if only one price is
   printed and quantity is 1, use it for both unit_price and total_price.
   A discount line ("DISC", "POTONGAN", a negative amount) is not an item:
   subtract it from the total_price of the item printed directly above it.
7. Distinguish food products from non-food products.
   is_food is true for anything edible bought at a supermarket, minimarket or
   market, including drinks, ice cream and seasoning mixes (e.g. "Bumbu Nasi
   Goreng"). is_food is false for non-edible goods (soap, tissue, plastic bags)
   and for ready-to-eat meals on a restaurant or cafe receipt (es teh, nasi
   goreng, burger, combo or "paket" meals).
   For food items set "category" to exactly one of these keys:
{{CATEGORIES}}
8. Do not treat the receipt's total as an item's price.
9. purchase_date must use YYYY-MM-DD.
10. Do not estimate nutritional values.
11. Return valid JSON only.
12. Do not calculate expiry dates.
PROMPT);

        $response = Http::timeout(120)
            // Gemini sering membalas 503 "high demand" sesaat; coba lagi sebelum scan dianggap gagal.
            ->retry(
                [2000, 5000],
                throw: false,
                when: fn ($e): bool => $e instanceof RequestException
                    && in_array($e->getCode(), [429, 500, 503, 504], true),
            )
            ->withHeaders([
                'x-goog-api-key' => config('services.gemini.key'),
            ])
            ->post(
                "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent",
                [
                    'contents' => [
                        [
                            'parts' => [
                                ['text' => $prompt],
                                [
                                    'inlineData' => [
                                        'mimeType' => $mimeType,
                                        'data' => base64_encode($image),
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'generationConfig' => [
                        'responseMimeType' => 'application/json',
                        'responseSchema' => self::responseSchema(),
                        'temperature' => 0.1,
                    ],
                ]
            );

        $response->throw();

        $text = $response->json(
            'candidates.0.content.parts.0.text'
        );

        if (! is_string($text) || $text === '') {
            throw new RuntimeException(
                'Gemini returned an empty response.'
            );
        }

        $result = json_decode(
            $text,
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        if (
            ! is_array($result) ||
            ! isset($result['items']) ||
            ! is_array($result['items'])
        ) {
            throw new RuntimeException(
                'Invalid receipt JSON structure.'
            );
        }

        return $result;
    }

    /**
     * Skema structured output: Gemini hanya boleh membalas satuan dan kategori yang dikenal aplikasi.
     *
     * @return array<string, mixed>
     */
    private static function responseSchema(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'store_name' => ['type' => 'STRING', 'nullable' => true],
                'purchase_date' => ['type' => 'STRING', 'nullable' => true],
                'total' => ['type' => 'INTEGER', 'nullable' => true],
                'items' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'name' => ['type' => 'STRING'],
                            'quantity' => ['type' => 'NUMBER'],
                            'unit' => ['type' => 'STRING', 'enum' => FoodItemService::UNITS],
                            'unit_price' => ['type' => 'INTEGER', 'nullable' => true],
                            'total_price' => ['type' => 'INTEGER', 'nullable' => true],
                            'weight_grams' => ['type' => 'NUMBER', 'nullable' => true],
                            'category' => ['type' => 'STRING', 'enum' => array_keys(FoodItemService::CATEGORY_GUIDE)],
                            'is_food' => ['type' => 'BOOLEAN'],
                        ],
                        'required' => ['name', 'quantity', 'unit', 'unit_price', 'total_price', 'weight_grams', 'category', 'is_food'],
                    ],
                ],
            ],
            'required' => ['store_name', 'purchase_date', 'total', 'items'],
        ];
    }
}
