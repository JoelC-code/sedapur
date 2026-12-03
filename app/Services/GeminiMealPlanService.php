<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Menyusun rencana menu 7 hari (pagi, siang, malam) dari isi kulkas memakai Gemini API,
 * mendahulukan bahan yang paling cepat kedaluwarsa di awal minggu.
 */
class GeminiMealPlanService
{
    private const MEAL_TIMES = ['pagi', 'siang', 'malam'];

    private const UNIT_ALIASES = [
        'gram' => 'g',
        'gr' => 'g',
        'kilogram' => 'kg',
        'liter' => 'l',
        'milliliter' => 'ml',
        'mililiter' => 'ml',
        'pcs' => 'buah',
        'pc' => 'buah',
        'potong' => 'buah',
        'siung' => 'buah',
        'batang' => 'ikat',
        'lembar' => 'bungkus',
        'pack' => 'bungkus',
        'pak' => 'bungkus',
        'sachet' => 'bungkus',
        'sdm' => 'g',
        'sdt' => 'g',
    ];

    /**
     * @param  list<array<string, mixed>>  $fridgeItems
     * @return array{recipes: list<array<string, mixed>>, schedule: list<array{day_offset: int, meal_time: string, recipe_index: int}>}
     */
    public function generateWeeklyPlan(array $fridgeItems, Carbon $weekStart): array
    {
        $apiKey = (string) config('services.gemini.key');
        $model = (string) config('services.gemini.model');

        if ($apiKey === '' || $model === '') {
            throw new RuntimeException('GEMINI_API_KEY belum diatur di server.');
        }

        $inventory = array_map(fn (array $item): array => [
            'nama' => $item['nama'],
            'jumlah' => $item['jumlah_angka'] ?? 1,
            'satuan' => $item['satuan'] ?? 'buah',
            'berat_gram' => $item['berat_gram'] ?? null,
            'sisa_hari' => $item['sisa_hari'] ?? null,
        ], array_slice($fridgeItems, 0, 30));

        $rangeLabel = $weekStart->format('Y-m-d').' s/d '.$weekStart->copy()->addDays(6)->format('Y-m-d');

        $prompt = <<<PROMPT
Kamu adalah perencana menu mingguan rumah tangga dan kos di Indonesia.

Susun rencana makan 7 hari penuh ({$rangeLabel}: Senin = day_offset 0 sampai Minggu = day_offset 6) untuk 3 waktu makan setiap hari ("pagi", "siang", "malam") berdasarkan stok kulkas di bawah ini.

Kembalikan JSON valid dengan struktur persis:
{
    "recipes": [
        {
            "key": "r1",
            "name": "Telur dadar bayam tomat",
            "description": "Sarapan praktis untuk menghabiskan bayam dan tomat yang hampir kedaluwarsa.",
            "servings": 2,
            "cook_minutes": 15,
            "calories_per_serving": 320,
            "protein_per_serving": 18,
            "carbs_per_serving": 9,
            "fat_per_serving": 22,
            "ingredients": [
                {
                    "name": "Bayam",
                    "amount_text": "1 ikat",
                    "quantity": 1,
                    "unit": "ikat",
                    "grams": 150
                },
                {
                    "name": "Tomat",
                    "amount_text": "2 buah",
                    "quantity": 2,
                    "unit": "buah",
                    "grams": 120
                },
                {
                    "name": "Telur ayam",
                    "amount_text": "2 butir",
                    "quantity": 2,
                    "unit": "butir",
                    "grams": 120
                },
                {
                    "name": "Bawang merah",
                    "amount_text": "3 buah",
                    "quantity": 3,
                    "unit": "buah",
                    "grams": 25
                }
            ],
            "steps": [
                "Cuci bayam dan tomat, lalu potong sesuai selera.",
                "Kocok telur dengan sejumput garam.",
                "Masak di wajan hingga matang kedua sisi."
            ]
        }
    ],
    "schedule": [
        { "day_offset": 0, "meal_time": "pagi", "recipe_key": "r1" }
    ]
}

Aturan wajib:
1. Buat 9 sampai 12 resep masakan rumahan/kos Indonesia yang bervariasi dan realistis di "recipes" (key "r1", "r2", dst.).
2. Jadwalkan bahan dengan "sisa_hari" paling kecil (<= 3 hari atau negatif) pada hari-hari awal minggu (day_offset 0-2) supaya tidak terbuang.
3. Gunakan nama bahan di "ingredients" yang konsisten dengan nama di daftar kulkas bila memakai bahan tersebut.
4. Setiap resep WAJIB mencantumkan SEMUA bahan utama dan pelengkap penting (3 sampai 6 bahan per resep), termasuk bahan yang disebut di nama masakan namun BELUM ada di kulkas (misalnya telur, roti tawar, beras, bawang putih, kecap, buah, dsb.) agar bahan yang belum ada otomatis masuk ke daftar belanja rumah. Jangan hanya menulis 1 bahan per resep!
5. Kolom "unit" WAJIB salah satu dari: g, kg, ml, l, butir, buah, ikat, bungkus, botol, kaleng, kotak.
6. Kolom "quantity" angka > 0, "grams" perkiraan berat dalam gram (> 0), "servings" dan "cook_minutes" bilangan bulat > 0.
7. Setiap resep minimal punya 3 langkah singkat di "steps" dalam bahasa Indonesia.
8. "schedule" WAJIB berisi tepat 21 entri (day_offset 0..6 x meal_time "pagi", "siang", "malam"), masing-masing menunjuk "recipe_key" yang ada di "recipes". Satu resep boleh dijadwalkan maksimal 2-3 kali di hari berbeda dengan rotasi wajar.
9. Kembalikan JSON saja tanpa markdown atau penjelasan tambahan.

Daftar bahan kulkas:
PROMPT;

        try {
            $response = Http::timeout(90)
                ->retry(
                    [2000, 5000],
                    throw: false,
                    when: fn ($e): bool => $e instanceof RequestException
                        && in_array($e->getCode(), [429, 500, 503, 504], true),
                )
                ->withHeaders(['x-goog-api-key' => $apiKey])
                ->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent", [
                    'contents' => [[
                        'parts' => [['text' => $prompt."\n".json_encode($inventory, JSON_UNESCAPED_UNICODE)]],
                    ]],
                    'generationConfig' => [
                        'responseMimeType' => 'application/json',
                        'temperature' => 0.4,
                        'maxOutputTokens' => 8192,
                    ],
                ]);
        } catch (ConnectionException) {
            throw new RuntimeException('Gemini tidak dapat dihubungi saat ini.');
        }

        if ($response->failed()) {
            throw new RuntimeException('Gemini tidak dapat dihubungi saat ini.');
        }

        $text = $response->json('candidates.0.content.parts.0.text');

        if (! is_string($text) || trim($text) === '') {
            throw new RuntimeException('Gemini tidak mengembalikan rencana menu.');
        }

        $decoded = json_decode($text, true);

        if (! is_array($decoded) || ! is_array($decoded['recipes'] ?? null)) {
            throw new RuntimeException('Format menu mingguan dari Gemini tidak valid.');
        }

        $recipes = [];
        $keyToIndex = [];

        foreach (array_slice($decoded['recipes'], 0, 21) as $idx => $raw) {
            if (! is_array($raw)) {
                continue;
            }

            $normalized = $this->normalizeRecipe($raw);

            if ($normalized === null) {
                continue;
            }

            $recipeIndex = count($recipes);
            $recipes[] = $normalized;

            $rawKey = mb_strtolower(trim((string) ($raw['key'] ?? 'r'.($idx + 1))));
            $keyToIndex[$rawKey] = $recipeIndex;
            $keyToIndex[mb_strtolower($normalized['name'])] = $recipeIndex;
        }

        if ($recipes === []) {
            throw new RuntimeException('Gemini tidak menghasilkan resep menu mingguan yang valid.');
        }

        $slotMap = [];

        foreach (is_array($decoded['schedule'] ?? null) ? $decoded['schedule'] : [] as $slot) {
            if (! is_array($slot)) {
                continue;
            }

            $dayOffset = isset($slot['day_offset']) && is_numeric($slot['day_offset']) ? (int) $slot['day_offset'] : -1;
            $mealTime = mb_strtolower(trim((string) ($slot['meal_time'] ?? '')));

            if ($dayOffset < 0 || $dayOffset > 6 || ! in_array($mealTime, self::MEAL_TIMES, true)) {
                continue;
            }

            $lookupKey = mb_strtolower(trim((string) ($slot['recipe_key'] ?? $slot['name'] ?? $slot['title'] ?? '')));
            if ($lookupKey !== '' && array_key_exists($lookupKey, $keyToIndex)) {
                $slotMap["{$dayOffset}:{$mealTime}"] = $keyToIndex[$lookupKey];
            }
        }

        $schedule = [];
        $fallbackCounter = 0;

        foreach (range(0, 6) as $dayOffset) {
            foreach (self::MEAL_TIMES as $mealTime) {
                $recipeIndex = $slotMap["{$dayOffset}:{$mealTime}"] ?? ($fallbackCounter % count($recipes));
                $fallbackCounter++;

                $schedule[] = [
                    'day_offset' => $dayOffset,
                    'meal_time' => $mealTime,
                    'recipe_index' => $recipeIndex,
                ];
            }
        }

        return [
            'recipes' => $recipes,
            'schedule' => $schedule,
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>|null
     */
    private function normalizeRecipe(array $raw): ?array
    {
        $name = Str::limit(trim((string) ($raw['name'] ?? '')), 120, '');
        $steps = array_values(array_filter(
            array_map(fn (mixed $s): string => trim((string) $s), is_array($raw['steps'] ?? null) ? $raw['steps'] : []),
            fn (string $s): bool => $s !== '',
        ));

        $ingredients = [];

        foreach (is_array($raw['ingredients'] ?? null) ? $raw['ingredients'] : [] as $item) {
            if (! is_array($item)) {
                continue;
            }

            $itemName = Str::limit(trim((string) ($item['name'] ?? '')), 100, '');

            if ($itemName === '') {
                continue;
            }

            $unit = $this->normalizeUnit((string) ($item['unit'] ?? 'buah'));
            $quantity = is_numeric($item['quantity'] ?? null) && (float) $item['quantity'] > 0
                ? round((float) $item['quantity'], 2)
                : 1.0;
            $grams = is_numeric($item['grams'] ?? null) && (float) $item['grams'] > 0
                ? round((float) $item['grams'], 1)
                : ($unit === 'g' ? round($quantity, 1) : null);
            $amountText = Str::limit(trim((string) ($item['amount_text'] ?? '')), 50, '');

            if ($amountText === '') {
                $amountText = str_replace('.', ',', (string) $quantity).' '.$unit;
            }

            $ingredients[] = [
                'name' => $itemName,
                'amount_text' => $amountText,
                'quantity' => $quantity,
                'unit' => $unit,
                'grams' => $grams,
            ];
        }

        if ($name === '' || $steps === [] || $ingredients === []) {
            return null;
        }

        return [
            'name' => $name,
            'description' => Str::limit(trim((string) ($raw['description'] ?? '')), 400, ''),
            'servings' => max(1, min(20, (int) round((float) ($raw['servings'] ?? 2)))),
            'cook_minutes' => max(5, min(300, (int) round((float) ($raw['cook_minutes'] ?? 20)))),
            'calories_per_serving' => max(0.0, round((float) ($raw['calories_per_serving'] ?? 0), 1)),
            'protein_per_serving' => max(0.0, round((float) ($raw['protein_per_serving'] ?? 0), 1)),
            'carbs_per_serving' => max(0.0, round((float) ($raw['carbs_per_serving'] ?? 0), 1)),
            'fat_per_serving' => max(0.0, round((float) ($raw['fat_per_serving'] ?? 0), 1)),
            'steps' => array_slice($steps, 0, 15),
            'ingredients' => array_slice($ingredients, 0, 20),
        ];
    }

    private function normalizeUnit(string $unit): string
    {
        $clean = mb_strtolower(trim($unit));
        $mapped = self::UNIT_ALIASES[$clean] ?? $clean;

        return in_array($mapped, FoodItemService::UNITS, true) ? $mapped : 'buah';
    }
}
