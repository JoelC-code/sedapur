<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Rencana menu mingguan per rumah (public.meal_plans + public.meal_plan_items),
 * terhubung ke public.recipes dan otomatis memasukkan bahan yang belum ada di kulkas
 * ke daftar belanja bersama (public.shopping_list_items).
 */
class MealPlanService
{
    public const MEAL_TIMES = ['pagi', 'siang', 'malam'];

    private const SELECT = 'id,week_start,expiring_count,created_at,updated_at,meal_plan_items(id,recipe_id,meal_date,meal_time,title,calories,priority_ingredients)';

    public function __construct(
        private SupabaseService $supabase,
        private GeminiMealPlanService $gemini,
        private RecipeService $recipes,
        private ShoppingListService $shoppingList,
    ) {}

    public function resolveWeekStart(?string $weekQuery): Carbon
    {
        if (is_string($weekQuery) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $weekQuery)) {
            try {
                return Carbon::createFromFormat('Y-m-d', $weekQuery, 'Asia/Jakarta')
                    ->startOfDay()
                    ->startOfWeek(Carbon::MONDAY);
            } catch (\Throwable) {
                // Jatuh ke minggu berjalan bila tanggal tidak valid.
            }
        }

        return Carbon::today('Asia/Jakarta')->startOfWeek(Carbon::MONDAY);
    }

    /**
     * Bahan yang segera kedaluwarsa (0-3 hari lagi). Yang sudah lewat tidak dihitung, sama seperti di Beranda.
     *
     * @param  list<array<string, mixed>>  $fridgeItems
     */
    public function expiringCount(array $fridgeItems): int
    {
        return collect($fridgeItems)->whereNotNull('sisa_hari')->whereBetween('sisa_hari', [0, 3])->count();
    }

    /**
     * Ambil rencana menu satu minggu untuk rumah aktif, atau null bila belum dibuat.
     *
     * @return array<string, mixed>|null
     */
    public function forWeek(string $accessToken, int $householdId, Carbon $weekStart): ?array
    {
        $monday = $weekStart->copy()->startOfDay()->startOfWeek(Carbon::MONDAY);

        $rows = $this->supabase->select($accessToken, 'meal_plans', [
            'select' => self::SELECT,
            'household_id' => "eq.{$householdId}",
            'week_start' => 'eq.'.$monday->toDateString(),
        ]);

        if (! isset($rows[0])) {
            return null;
        }

        return $this->toViewPlan($rows[0], $monday);
    }

    /**
     * Jadwal makan hari ini (pagi, siang, malam) untuk kartu Beranda, atau null bila minggu ini belum disusun.
     *
     * @return array<string, array{nama: string, kalori: int, recipe_id: int|null, prioritas: list<string>}>|null
     */
    public function todayMeals(string $accessToken, int $householdId): ?array
    {
        $today = Carbon::today('Asia/Jakarta');
        $plan = $this->forWeek($accessToken, $householdId, $today->copy()->startOfWeek(Carbon::MONDAY));

        if ($plan === null) {
            return null;
        }

        $found = collect($plan['days'])->firstWhere('is_today', true) ?? ($plan['days'][0] ?? null);

        return $found ? $found['meals'] : null;
    }

    /**
     * Buat (atau buat ulang) menu 7 hari dengan Gemini, simpan resep & jadwalnya, lalu otomatis
     * tambahkan bahan yang belum ada di kulkas ke daftar belanja bersama.
     *
     * @param  list<array<string, mixed>>  $fridgeItems
     * @return array{plan_id: int, recipes_count: int, shopping_added: int}
     */
    public function generateForWeek(string $accessToken, int $householdId, Carbon $weekStart, array $fridgeItems): array
    {
        $monday = $weekStart->copy()->startOfDay()->startOfWeek(Carbon::MONDAY);
        $generated = $this->gemini->generateWeeklyPlan($fridgeItems, $monday);

        $existing = $this->supabase->select($accessToken, 'meal_plans', [
            'select' => 'id',
            'household_id' => "eq.{$householdId}",
            'week_start' => 'eq.'.$monday->toDateString(),
        ]);

        if (isset($existing[0]['id'])) {
            $oldPlanId = (int) $existing[0]['id'];

            // Belanja menu lama yang belum dibeli ikut hilang; yang sudah dicentang dan yang ditulis anggota tetap.
            $this->supabase->delete($accessToken, 'shopping_list_items', [
                'household_id' => "eq.{$householdId}",
                'meal_plan_id' => "eq.{$oldPlanId}",
                'is_checked' => 'eq.false',
            ]);

            // Hapus resep lama dari menu minggu ini yang belum disimpan user agar daftar resep tidak menumpuk.
            $this->supabase->delete($accessToken, 'recipes', [
                'household_id' => "eq.{$householdId}",
                'meal_plan_id' => "eq.{$oldPlanId}",
                'is_saved' => 'eq.false',
            ]);

            $this->supabase->delete($accessToken, 'meal_plans', [
                'id' => "eq.{$oldPlanId}",
                'household_id' => "eq.{$householdId}",
            ]);
        }

        $planRow = $this->supabase->insert($accessToken, 'meal_plans', [
            'household_id' => $householdId,
            'week_start' => $monday->toDateString(),
            'expiring_count' => $this->expiringCount($fridgeItems),
        ], 'id');

        $planId = (int) ($planRow['id'] ?? 0);

        if ($planId <= 0) {
            throw new RuntimeException('Menu mingguan belum bisa disimpan.');
        }

        $recipePayloads = array_map(fn (array $recipe): array => [
            'household_id' => $householdId,
            'meal_plan_id' => $planId,
            'name' => $recipe['name'],
            'description' => $recipe['description'] !== '' ? $recipe['description'] : null,
            'steps' => $recipe['steps'],
            'servings' => $recipe['servings'],
            'cook_minutes' => $recipe['cook_minutes'],
            'calories_per_serving' => $recipe['calories_per_serving'],
            'protein_per_serving' => $recipe['protein_per_serving'],
            'carbs_per_serving' => $recipe['carbs_per_serving'],
            'fat_per_serving' => $recipe['fat_per_serving'],
            'is_ai_generated' => true,
            'is_saved' => false,
        ], $generated['recipes']);

        $insertedRecipes = $this->supabase->insertMany($accessToken, 'recipes', $recipePayloads, 'id');

        $recipeIdsByIndex = [];
        $ingredientPayloads = [];

        foreach ($generated['recipes'] as $idx => $recipe) {
            $recipeId = (int) ($insertedRecipes[$idx]['id'] ?? 0);

            if ($recipeId <= 0) {
                continue;
            }

            $recipeIdsByIndex[$idx] = $recipeId;

            foreach ($recipe['ingredients'] as $sortOrder => $ingredient) {
                $ingredientPayloads[] = [
                    'recipe_id' => $recipeId,
                    'household_id' => $householdId,
                    'name' => $ingredient['name'],
                    'amount_text' => $ingredient['amount_text'],
                    'quantity' => $ingredient['quantity'],
                    'unit' => $ingredient['unit'],
                    'grams' => $ingredient['grams'],
                    'sort_order' => $sortOrder,
                ];
            }
        }

        $this->supabase->insertMany($accessToken, 'recipe_ingredients', $ingredientPayloads, 'id');

        $mealItemPayloads = [];

        foreach ($generated['schedule'] as $slot) {
            $recipeIdx = $slot['recipe_index'];
            $recipe = $generated['recipes'][$recipeIdx];
            $mealDate = $monday->copy()->addDays($slot['day_offset'])->toDateString();

            $mealItemPayloads[] = [
                'meal_plan_id' => $planId,
                'household_id' => $householdId,
                'recipe_id' => $recipeIdsByIndex[$recipeIdx] ?? null,
                'meal_date' => $mealDate,
                'meal_time' => $slot['meal_time'],
                'title' => $recipe['name'],
                'calories' => (int) round((float) $recipe['calories_per_serving']),
                'priority_ingredients' => $this->priorityIngredientsFor($recipe['ingredients'], $fridgeItems),
            ];
        }

        $this->supabase->insertMany($accessToken, 'meal_plan_items', $mealItemPayloads, 'id');

        // Resep yang dijadwalkan 3 kali butuh bahannya 3 kali; resep yang tidak dijadwalkan tidak dibeli.
        // Hari yang sudah lewat tidak dimasak lagi, jadi bahannya tidak dibeli.
        $today = Carbon::today('Asia/Jakarta');
        $upcoming = array_filter($generated['schedule'], fn (array $slot): bool => $monday->copy()->addDays($slot['day_offset'])->gte($today));
        $timesByIndex = array_count_values(array_column($upcoming, 'recipe_index'));
        $allIngredients = [];
        foreach ($generated['recipes'] as $idx => $recipe) {
            foreach ($recipe['ingredients'] as $ingredient) {
                $allIngredients[] = [...$ingredient, 'times' => $timesByIndex[$idx] ?? 0];
            }
        }

        $shoppingAdded = $this->syncIngredientsToShoppingList($accessToken, $householdId, $planId, $allIngredients, $fridgeItems);

        return [
            'plan_id' => $planId,
            'recipes_count' => count($recipeIdsByIndex),
            'shopping_added' => $shoppingAdded,
        ];
    }

    /**
     * Sinkronkan ulang bahan resep menu minggu tertentu yang saat ini belum tersedia di kulkas ke daftar belanja.
     *
     * @param  list<array<string, mixed>>  $fridgeItems
     * @return int|null null bila minggu tersebut belum punya menu
     */
    public function syncWeekMissingToShoppingList(string $accessToken, int $householdId, Carbon $weekStart, array $fridgeItems): ?int
    {
        $monday = $weekStart->copy()->startOfDay()->startOfWeek(Carbon::MONDAY);

        $plans = $this->supabase->select($accessToken, 'meal_plans', [
            'select' => 'id,meal_plan_items(recipe_id,meal_date)',
            'household_id' => "eq.{$householdId}",
            'week_start' => 'eq.'.$monday->toDateString(),
        ]);

        if (! isset($plans[0])) {
            return null;
        }

        // Berapa kali tiap resep dijadwalkan mulai hari ini; hari yang sudah lewat tidak perlu dibeli bahannya.
        $today = Carbon::today('Asia/Jakarta')->toDateString();
        $timesByRecipe = array_count_values(array_filter(array_map(
            fn (array $item): int => (string) ($item['meal_date'] ?? '') >= $today ? (int) ($item['recipe_id'] ?? 0) : 0,
            is_array($plans[0]['meal_plan_items'] ?? null) ? $plans[0]['meal_plan_items'] : [],
        )));

        if ($timesByRecipe === []) {
            return 0;
        }

        $ingredientRows = $this->supabase->select($accessToken, 'recipe_ingredients', [
            'select' => 'recipe_id,name,quantity,unit',
            'household_id' => "eq.{$householdId}",
            'recipe_id' => 'in.('.implode(',', array_keys($timesByRecipe)).')',
        ]);

        $ingredients = array_map(
            fn (array $row): array => [...$row, 'times' => $timesByRecipe[(int) ($row['recipe_id'] ?? 0)] ?? 0],
            $ingredientRows,
        );

        return $this->syncIngredientsToShoppingList($accessToken, $householdId, (int) $plans[0]['id'], $ingredients, $fridgeItems);
    }

    /**
     * Masukkan kekurangan bahan menu ke daftar belanja.
     *
     * Kebutuhan dijumlahkan per nama + satuan (dikali "times", berapa kali resepnya dijadwalkan), lalu dikurangi
     * stok kulkas dengan satuan yang sama. Stok dengan satuan lain tidak bisa dibandingkan, jadi dianggap cukup.
     * Bumbu dasar dan bahan yang sudah ada di daftar belanja (belum dicentang) dilewati.
     *
     * @param  list<array<string, mixed>>  $ingredients
     * @param  list<array<string, mixed>>  $fridgeItems
     */
    private function syncIngredientsToShoppingList(string $accessToken, int $householdId, int $planId, array $ingredients, array $fridgeItems): int
    {
        $needed = [];

        foreach ($ingredients as $ingredient) {
            $name = trim((string) ($ingredient['name'] ?? ''));
            $times = (int) ($ingredient['times'] ?? 1);

            if ($name === '' || $times < 1 || $this->recipes->isPantryStaple($name)) {
                continue;
            }

            $unit = in_array($ingredient['unit'] ?? '', FoodItemService::UNITS, true) ? (string) $ingredient['unit'] : 'buah';
            $key = mb_strtolower($name).'|'.$unit;
            $needed[$key] ??= ['name' => $name, 'quantity' => 0.0, 'unit' => $unit];
            $needed[$key]['quantity'] += max(0.01, (float) ($ingredient['quantity'] ?? 1)) * $times;
        }

        if ($needed === []) {
            return 0;
        }

        $listedNames = array_map(
            fn (array $item): string => mb_strtolower(trim((string) $item['nama'])),
            array_filter($this->shoppingList->forHousehold($accessToken, $householdId), fn (array $item): bool => ! $item['dicentang']),
        );

        $toInsert = [];

        foreach ($needed as $item) {
            $inFridge = array_filter($fridgeItems, fn (array $fridgeItem): bool => $this->recipes->matchFridgeItem($item['name'], [$fridgeItem]) !== null);
            $sameUnit = array_filter($inFridge, fn (array $fridgeItem): bool => ($fridgeItem['satuan'] ?? null) === $item['unit']);

            if (count($sameUnit) < count($inFridge)) {
                continue;
            }

            $shortfall = round($item['quantity'] - array_sum(array_map(fn (array $fridgeItem): float => (float) ($fridgeItem['jumlah_angka'] ?? 0), $sameUnit)), 2);

            // Sama persis saja: "telur" di daftar tidak boleh menutupi "telur puyuh" yang memang perlu dibeli.
            if ($shortfall <= 0 || in_array(mb_strtolower($item['name']), $listedNames, true)) {
                continue;
            }

            $toInsert[] = [
                'household_id' => $householdId,
                'name' => $item['name'],
                'quantity' => $shortfall,
                'unit' => $item['unit'],
                'meal_plan_id' => $planId,
            ];
        }

        if ($toInsert === []) {
            return 0;
        }

        $inserted = $this->supabase->insertMany($accessToken, 'shopping_list_items', $toInsert, 'id');

        return count($inserted);
    }

    /**
     * @param  list<array<string, mixed>>  $ingredients
     * @param  list<array<string, mixed>>  $fridgeItems
     * @return list<string>
     */
    private function priorityIngredientsFor(array $ingredients, array $fridgeItems): array
    {
        $names = [];

        foreach ($ingredients as $ingredient) {
            $match = $this->recipes->matchFridgeItem((string) ($ingredient['name'] ?? ''), $fridgeItems);

            if ($match !== null && ($match['sisa_hari'] ?? null) !== null && (int) $match['sisa_hari'] <= 3) {
                $names[] = (string) $match['nama'];
            }
        }

        return array_slice(array_values(array_unique($names)), 0, 3);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function toViewPlan(array $row, Carbon $monday): array
    {
        $itemsByKey = [];

        foreach (is_array($row['meal_plan_items'] ?? null) ? $row['meal_plan_items'] : [] as $item) {
            if (! is_array($item)) {
                continue;
            }

            $date = (string) ($item['meal_date'] ?? '');
            $time = (string) ($item['meal_time'] ?? '');
            $itemsByKey["{$date}:{$time}"] = $item;
        }

        $days = [];
        $totalWeekCalories = 0;

        foreach (range(0, 6) as $offset) {
            $date = $monday->copy()->addDays($offset);
            $dateKey = $date->toDateString();
            $meals = [];

            foreach (self::MEAL_TIMES as $time) {
                $slot = $itemsByKey["{$dateKey}:{$time}"] ?? null;
                $calories = (int) ($slot['calories'] ?? 0);
                $totalWeekCalories += $calories;
                $priorities = is_array($slot['priority_ingredients'] ?? null)
                    ? array_values(array_filter(array_map('strval', $slot['priority_ingredients'])))
                    : [];

                $meals[$time] = [
                    'nama' => (string) ($slot['title'] ?? 'Belum dijadwalkan'),
                    'kalori' => $calories,
                    'recipe_id' => isset($slot['recipe_id']) && (int) $slot['recipe_id'] > 0 ? (int) $slot['recipe_id'] : null,
                    'prioritas' => $priorities,
                ];
            }

            $days[] = [
                'date' => $date,
                'is_today' => $date->isSameDay(Carbon::today('Asia/Jakarta')),
                'meals' => $meals,
            ];
        }

        $updatedAt = isset($row['updated_at'])
            ? Carbon::parse((string) $row['updated_at'])->timezone('Asia/Jakarta')
            : Carbon::now('Asia/Jakarta');

        return [
            'id' => (int) ($row['id'] ?? 0),
            'mulai' => $monday,
            'selesai' => $monday->copy()->addDays(6),
            'expiring_count' => (int) ($row['expiring_count'] ?? 0),
            'dibuat_label' => 'Disusun '.$updatedAt->translatedFormat('D, H:i'),
            'rata_kalori' => (int) round($totalWeekCalories / 7),
            'days' => $days,
        ];
    }
}
