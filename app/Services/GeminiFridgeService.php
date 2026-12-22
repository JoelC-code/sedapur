<?php

namespace App\Services;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GeminiFridgeService
{
    public function extract(string $image, string $mimeType): array
    {
        $model = config('services.gemini.model');

        $prompt = str_replace('{{CATEGORIES}}', FoodItemService::categoryGuide(), <<<'PROMPT'
         You are a food recognition system for Indonesian households.

Look at the photo of a refrigerator, pantry, or food storage and identify
every distinct food or drink item you can see.

Return JSON with this exact structure:

{
    "items": [
        {
            "name": "Telur Ayam",
            "quantity": 6,
            "unit": "butir",
            "weight_grams": null,
            "category": "susu_telur",
            "is_food": true
        }
    ]
}

Rules:

1. List each distinct item once. Group identical items (e.g. 6 eggs is one
   entry with quantity 6), do not repeat them.
2. Use Indonesian names, as commonly used in Indonesia
   (e.g. "Telur Ayam", "Susu UHT", "Bayam", "Cabai Merah").
   If a product has a readable brand or label, include it.
3. quantity is the number of units you can count. If you cannot tell,
   use 1. Never use 0 for quantity.
4. unit must be one of: g, kg, ml, l, butir, buah, ikat, bungkus, botol,
   kaleng, kotak. Choose the most natural one (eggs -> butir, leafy greens
   -> ikat, milk carton -> kotak, bottled drinks -> botol, packaged items ->
   bungkus). Use "buah" if unsure.
5. category must be exactly one of these keys:
{{CATEGORIES}}
6. weight_grams: the size of ONE package in grams (or ml for liquids), only
   if it is clearly printed on a visible label (6 cans of "189 ml" -> 189,
   quantity 6). Otherwise use null. Do not guess.
7. Food inside a container (a tupperware of rendang, a covered plate of
   fried rice, an opened can of sardines) is listed as that food, not as the
   container. Cooked food and leftovers are food.
8. is_food is false only for things that are not eaten: medicine, cosmetics,
   ice trays, empty containers or empty bottles. Include them only if clearly
   visible, otherwise skip them.
9. Ignore items that are too blurry, hidden, or ambiguous to identify.
   Do not invent items.
10. Only list physical items stored in the photo. If the photo is not of a
    fridge, pantry or food storage (for example a receipt, a person or a
    screen), return {"items": []}. Do not read items from printed text.
11. Do not estimate nutritional values.
12. Do not calculate expiry dates or freshness.
13. Return valid JSON only.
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
                'Invalid fridge JSON structure.'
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
                'items' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'name' => ['type' => 'STRING'],
                            'quantity' => ['type' => 'NUMBER'],
                            'unit' => ['type' => 'STRING', 'enum' => FoodItemService::UNITS],
                            'weight_grams' => ['type' => 'NUMBER', 'nullable' => true],
                            'category' => ['type' => 'STRING', 'enum' => array_keys(FoodItemService::CATEGORY_GUIDE)],
                            'is_food' => ['type' => 'BOOLEAN'],
                        ],
                        'required' => ['name', 'quantity', 'unit', 'weight_grams', 'category', 'is_food'],
                    ],
                ],
            ],
            'required' => ['items'],
        ];
    }
}
