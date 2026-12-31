<?php

use App\Services\FoodItemService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'services.supabase.url' => 'https://test.supabase.co',
        'services.supabase.publishable_key' => 'sb_publishable_test',
        'services.gemini.key' => 'gemini-test-key',
        'services.gemini.model' => 'gemini-3.5-flash-lite',
    ]);
    Http::preventStrayRequests();
    Carbon::setTestNow('2026-12-03 12:00:00');
});

afterEach(fn () => Carbon::setTestNow());

it('shows the empty weekly menu state and week navigation when no plan exists yet', function () {
    Http::fake([
        'test.supabase.co/rest/v1/household_members*' => Http::response([]),
        'test.supabase.co/rest/v1/food_items*' => Http::response([
            [
                'id' => 1,
                'name' => 'Bayam',
                'category' => 'sayur',
                'quantity' => 2,
                'initial_quantity' => 2,
                'unit' => 'ikat',
                'weight_grams' => 300,
                'price' => 6000,
                'purchased_at' => '2026-12-01',
                'expires_at' => '2026-12-04',
                'input_source' => 'manual',
                'status' => 'tersedia',
                'added_by' => null,
            ],
            // Sudah lewat: tetap tersedia, tapi bukan "segera kedaluwarsa".
            ['id' => 2, 'name' => 'Tahu', 'category' => 'protein', 'quantity' => 1, 'unit' => 'pack', 'weight_grams' => null, 'price' => null, 'purchased_at' => null, 'input_source' => 'manual', 'added_by' => null, 'expires_at' => '2026-12-01', 'status' => 'tersedia'],
        ]),
        'test.supabase.co/rest/v1/meal_plans*' => Http::response([]),
    ]);

    $this->withSession(supabaseSession())
        ->get('/menu')
        ->assertOk()
        ->assertSee('Susun menu 7 hari dari isi kulkasmu')
        ->assertSee('2 bahan tersedia di kulkas · 1 bahan segera kedaluwarsa')
        ->assertSee('minggu=2026-11-23', false)
        ->assertSee('minggu=2026-12-07', false);
});

it('displays the weekly schedule on /menu and today meals on dashboard when a plan exists', function () {
    $items = [];
    foreach (range(0, 6) as $offset) {
        $date = Carbon::parse('2026-11-30')->addDays($offset)->toDateString();
        $items[] = ['id' => $offset * 3 + 1, 'recipe_id' => 10, 'meal_date' => $date, 'meal_time' => 'pagi', 'title' => 'Dadar bayam', 'calories' => 310, 'priority_ingredients' => ['Bayam']];
        $items[] = ['id' => $offset * 3 + 2, 'recipe_id' => 11, 'meal_date' => $date, 'meal_time' => 'siang', 'title' => 'Soto ayam kampung', 'calories' => 520, 'priority_ingredients' => []];
        $items[] = ['id' => $offset * 3 + 3, 'recipe_id' => 12, 'meal_date' => $date, 'meal_time' => 'malam', 'title' => 'Tumis tahu', 'calories' => 380, 'priority_ingredients' => []];
    }

    $planPayload = [[
        'id' => 5,
        'week_start' => '2026-11-30',
        'expiring_count' => 2,
        'created_at' => '2026-12-01T01:00:00+00:00',
        'updated_at' => '2026-12-01T01:00:00+00:00',
        'meal_plan_items' => $items,
    ]];

    Http::fake([
        'test.supabase.co/rest/v1/household_members*' => Http::response([]),
        'test.supabase.co/rest/v1/food_items*' => Http::response([]),
        'test.supabase.co/rest/v1/activity_logs*' => Http::response([]),
        'test.supabase.co/rest/v1/food_waste*' => Http::response([]),
        'test.supabase.co/rest/v1/consumption*' => Http::response([]),
        'test.supabase.co/rest/v1/meal_plans*' => Http::response($planPayload),
    ]);

    $this->withSession(supabaseSession())
        ->get('/menu')
        ->assertOk()
        ->assertSee('Dadar bayam')
        ->assertSee('Soto ayam kampung')
        ->assertSee('Mendahulukan 2 bahan hampir kedaluwarsa')
        ->assertSee(route('recipes.show', 10), false);

    $this->withSession(supabaseSession())
        ->get('/')
        ->assertOk()
        ->assertSeeInOrder(['Menu hari ini', 'Dadar bayam', 'Soto ayam kampung', 'Tumis tahu']);
});

it('generates a 7-day meal plan with Gemini and auto-adds missing ingredients to the shopping list without duplicates', function () {
    $geminiJson = json_encode([
        'recipes' => [
            [
                'key' => 'r1',
                'name' => 'Telur dadar bayam',
                'description' => 'Habiskan bayam yang hampir layu.',
                'servings' => 2,
                'cook_minutes' => 15,
                'calories_per_serving' => 320,
                'protein_per_serving' => 18,
                'carbs_per_serving' => 8,
                'fat_per_serving' => 22,
                'ingredients' => [
                    ['name' => 'Bayam', 'amount_text' => '1 ikat', 'quantity' => 1, 'unit' => 'ikat', 'grams' => 150],
                    ['name' => 'Telur ayam', 'amount_text' => '2 butir', 'quantity' => 2, 'unit' => 'butir', 'grams' => 120],
                    ['name' => 'Daun bawang', 'amount_text' => '1 ikat', 'quantity' => 1, 'unit' => 'ikat', 'grams' => 30],
                ],
                'steps' => ['Cuci bayam.', 'Kocok telur.', 'Masak hingga matang.'],
            ],
            [
                'key' => 'r2',
                'name' => 'Sup tahu bawang',
                'description' => 'Sup hangat malam hari.',
                'servings' => 2,
                'cook_minutes' => 20,
                'calories_per_serving' => 280,
                'protein_per_serving' => 15,
                'carbs_per_serving' => 12,
                'fat_per_serving' => 14,
                'ingredients' => [
                    ['name' => 'Tahu putih', 'amount_text' => '4 buah', 'quantity' => 4, 'unit' => 'buah', 'grams' => 200],
                    ['name' => 'Daun bawang', 'amount_text' => '1 ikat', 'quantity' => 1, 'unit' => 'ikat', 'grams' => 30],
                    ['name' => 'Wortel', 'amount_text' => '2 buah', 'quantity' => 2, 'unit' => 'buah', 'grams' => 150],
                    ['name' => 'Garam', 'amount_text' => '1 sdt', 'quantity' => 5, 'unit' => 'g', 'grams' => 5],
                ],
                'steps' => ['Didihkan air.', 'Masukkan wortel dan tahu.', 'Taburi daun bawang.'],
            ],
        ],
        'schedule' => [
            ['day_offset' => 0, 'meal_time' => 'pagi', 'recipe_key' => 'r1'],
            ['day_offset' => 0, 'meal_time' => 'siang', 'recipe_key' => 'r2'],
        ],
    ], JSON_UNESCAPED_UNICODE);

    Http::fake([
        'generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [[
                'content' => ['parts' => [['text' => $geminiJson]]],
            ]],
        ]),
        'test.supabase.co/rest/v1/food_items*' => Http::response([
            [
                'id' => 1,
                'name' => 'Bayam segar',
                'category' => 'sayur',
                'quantity' => 2,
                'initial_quantity' => 2,
                'unit' => 'ikat',
                'weight_grams' => 300,
                'price' => 6000,
                'purchased_at' => '2026-12-01',
                'expires_at' => '2026-12-04',
                'input_source' => 'manual',
                'status' => 'tersedia',
                'added_by' => null,
            ],
        ]),
        'test.supabase.co/rest/v1/meal_plans*' => function (Request $request) {
            if ($request->method() === 'GET') {
                return Http::response([]);
            }

            return Http::response([['id' => 77]], 201);
        },
        'test.supabase.co/rest/v1/recipes*' => Http::response([['id' => 101], ['id' => 102]], 201),
        'test.supabase.co/rest/v1/recipe_ingredients*' => Http::response([['id' => 1]], 201),
        'test.supabase.co/rest/v1/meal_plan_items*' => Http::response(array_map(fn (int $i) => ['id' => $i], range(1, 21)), 201),
        'test.supabase.co/rest/v1/shopping_list_items*' => function (Request $request) {
            if ($request->method() === 'GET') {
                // Wortel sudah ada di daftar belanja yang belum dicentang, jadi tidak boleh diduplikasi.
                // "Telur" bukan "Telur ayam", jadi Telur ayam tetap harus masuk.
                return Http::response([
                    ['id' => 9, 'name' => 'Wortel', 'quantity' => 2, 'unit' => 'buah', 'is_checked' => false, 'created_at' => '2026-12-03T01:00:00+00:00'],
                    ['id' => 10, 'name' => 'Telur', 'quantity' => 1, 'unit' => 'buah', 'is_checked' => false, 'created_at' => '2026-12-03T01:00:00+00:00'],
                ]);
            }

            return Http::response(array_map(fn (int $i) => ['id' => $i], range(1, count($request->data()))), 201);
        },
    ]);

    $this->withSession(supabaseSession())
        ->post('/menu/buat', ['week_start' => '2026-11-30'])
        ->assertRedirect(route('menu.index', ['minggu' => '2026-11-30']))
        ->assertSessionHas('status', 'Menu 7 hari berhasil disusun dengan AI. 4 bahan yang belum ada di kulkas otomatis masuk ke daftar belanja.');

    // Structured output: satuan bahan dan waktu makan dibatasi ke nilai yang dikenal aplikasi.
    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'generativelanguage.googleapis.com')
        && $request['generationConfig']['responseSchema']['properties']['schedule']['items']['properties']['meal_time']['enum'] === ['pagi', 'siang', 'malam']
        && $request['generationConfig']['responseSchema']['properties']['recipes']['items']['properties']['ingredients']['items']['properties']['unit']['enum'] === FoodItemService::UNITS
        && in_array('key', $request['generationConfig']['responseSchema']['properties']['recipes']['items']['required'], true));

    // Pastikan 21 slot makan tersimpan sekaligus.
    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && str_contains($request->url(), '/rest/v1/meal_plan_items')
        && count($request->data()) === 21
        && $request->data()[0]['priority_ingredients'] === ['Bayam segar']);

    // 21 slot diisi bergantian; hari ini Kamis, jadi yang dibeli hanya 12 slot sisanya: r1 6 kali, r2 6 kali.
    // Bayam: butuh 6 ikat, kulkas punya 2 -> beli 4. Wortel sudah di daftar belanja, Garam bumbu dasar -> dilewati.
    Http::assertSent(function (Request $request): bool {
        if ($request->method() !== 'POST' || ! str_contains($request->url(), '/rest/v1/shopping_list_items')) {
            return false;
        }

        $rows = array_map(fn (array $row): string => "{$row['name']} {$row['quantity']} {$row['unit']}", $request->data());

        return $rows === ['Bayam 4 ikat', 'Telur ayam 12 butir', 'Daun bawang 12 ikat', 'Tahu putih 24 buah']
            && array_unique(array_column($request->data(), 'meal_plan_id')) === [77];
    });
});

function fakeSimpleMenu(array $existingPlans = []): void
{
    Http::fake([
        'generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode([
            'recipes' => [[
                'key' => 'r1', 'name' => 'Tumis bayam', 'description' => '', 'servings' => 1, 'cook_minutes' => 10,
                'calories_per_serving' => 100, 'protein_per_serving' => 3, 'carbs_per_serving' => 5, 'fat_per_serving' => 4,
                'ingredients' => [['name' => 'Bayam', 'amount_text' => '1 ikat', 'quantity' => 1, 'unit' => 'ikat', 'grams' => 150]],
                'steps' => ['Cuci.', 'Potong.', 'Tumis.'],
            ]],
            'schedule' => [],
        ])]]]]]]),
        'test.supabase.co/rest/v1/food_items*' => Http::response([
            ['id' => 1, 'name' => 'Tomat', 'category' => 'sayur', 'quantity' => 2, 'initial_quantity' => 2, 'unit' => 'buah', 'weight_grams' => null, 'price' => null,
                'purchased_at' => '2026-12-01', 'expires_at' => '2026-12-04', 'input_source' => 'manual', 'status' => 'tersedia', 'added_by' => null],
        ]),
        'test.supabase.co/rest/v1/meal_plans*' => fn (Request $request) => $request->method() === 'GET'
            ? Http::response($existingPlans)
            : Http::response([['id' => 77]]),
        'test.supabase.co/rest/v1/recipes*' => Http::response([['id' => 101]]),
        'test.supabase.co/rest/v1/shopping_list_items*' => fn (Request $request) => $request->method() === 'GET'
            ? Http::response([])
            : Http::response([['id' => 1]]),
        'test.supabase.co/*' => Http::response([['id' => 1]]),
    ]);
}

it('schedules expiring ingredients from today on, not on days that already passed', function (string $now, string $week, string $rule, bool $mentionsPastDays) {
    Carbon::setTestNow($now);
    fakeSimpleMenu();

    $this->withSession(supabaseSession())->post('/menu/buat', ['week_start' => $week])->assertRedirect();

    Http::assertSent(function (Request $request) use ($rule, $mentionsPastDays): bool {
        if (! str_contains($request->url(), 'generativelanguage.googleapis.com')) {
            return false;
        }

        $prompt = $request['contents'][0]['parts'][0]['text'];

        return str_contains($prompt, $rule) && str_contains($prompt, 'sudah lewat') === $mentionsPastDays;
    });
})->with([
    'Monday' => ['2026-11-30 12:00:00', '2026-11-30', 'pada day_offset 0 sampai 2 supaya', false],
    'Thursday' => ['2026-12-03 12:00:00', '2026-11-30', 'pada day_offset 3 sampai 5 supaya', true],
    'Sunday' => ['2026-12-06 12:00:00', '2026-11-30', 'pada day_offset 6 sampai 6 supaya', true],
    'Monday 01:00 WIB, still Sunday in UTC' => ['2026-12-06 18:00:00', '2026-12-07', 'pada day_offset 0 sampai 2 supaya', false],
    'Tuesday 01:00 WIB, still Monday in UTC' => ['2026-12-07 18:00:00', '2026-12-07', 'pada day_offset 1 sampai 3 supaya', true],
    'next week' => ['2026-12-03 12:00:00', '2026-12-07', 'pada day_offset 0 sampai 2 supaya', false],
]);

it('removes the unbought shopping of the old menu before it is regenerated', function () {
    fakeSimpleMenu([['id' => 55]]);

    $this->withSession(supabaseSession())->post('/menu/buat', ['week_start' => '2026-11-30'])->assertRedirect();

    $calls = Http::recorded(fn (Request $request) => in_array($request->method(), ['DELETE', 'POST'], true) && str_contains($request->url(), '/rest/v1/'))
        ->map(fn (array $pair): string => $pair[0]->method().' '.urldecode(str($pair[0]->url())->after('/rest/v1/')))
        ->values();
    $deleteShopping = $calls->search(fn (string $call): bool => str_starts_with($call, 'DELETE shopping_list_items'));

    expect($calls[$deleteShopping])->toContain('household_id=eq.1', 'meal_plan_id=eq.55', 'is_checked=eq.false')
        ->and($deleteShopping)->toBe(0)
        ->and($deleteShopping)->toBeLessThan($calls->search(fn (string $call): bool => str_starts_with($call, 'POST shopping_list_items')));
});

it('leaves the shopping list alone when a week gets its first menu', function () {
    fakeSimpleMenu();

    $this->withSession(supabaseSession())->post('/menu/buat', ['week_start' => '2026-11-30'])->assertRedirect();

    Http::assertNotSent(fn (Request $request) => $request->method() === 'DELETE');
});

it('tells the user to retry and saves nothing when the Gemini menu is cut off', function () {
    Http::fake([
        'generativelanguage.googleapis.com/*' => Http::response(['candidates' => [[
            'finishReason' => 'MAX_TOKENS',
            'content' => ['parts' => [['text' => '{"recipes": [{"key": "r1", "name": "Sup']]],
        ]]]),
        'test.supabase.co/rest/v1/food_items*' => Http::response([
            ['id' => 1, 'name' => 'Bayam', 'category' => 'sayur', 'quantity' => 2, 'initial_quantity' => 2, 'unit' => 'ikat', 'weight_grams' => null, 'price' => null,
                'purchased_at' => '2026-12-01', 'expires_at' => '2026-12-04', 'input_source' => 'manual', 'status' => 'tersedia', 'added_by' => null],
        ]),
    ]);

    $this->withSession(supabaseSession())
        ->post('/menu/buat', ['week_start' => '2026-11-30'])
        ->assertRedirect(route('menu.index', ['minggu' => '2026-11-30']))
        ->assertSessionHas('status', 'Rencana menu dari Gemini terpotong. Coba buat ulang.');

    Http::assertNotSent(fn (Request $request) => $request->method() === 'POST' && str_contains($request->url(), '/rest/v1/'));
});

it('syncs newly missing weekly menu ingredients into the shopping list on demand', function () {
    Http::fake([
        'test.supabase.co/rest/v1/food_items*' => Http::response([]),
        'test.supabase.co/rest/v1/meal_plans*' => Http::response([[
            'id' => 77,
            'meal_plan_items' => [
                ['recipe_id' => 101, 'meal_date' => '2026-12-02'],
                ['recipe_id' => 101, 'meal_date' => '2026-12-03'],
                ['recipe_id' => 102, 'meal_date' => '2026-12-04'],
                ['recipe_id' => 101, 'meal_date' => '2026-12-06'],
            ],
        ]]),
        'test.supabase.co/rest/v1/recipe_ingredients*' => Http::response([
            ['recipe_id' => 101, 'name' => 'Bawang merah', 'quantity' => 5, 'unit' => 'buah'],
            ['recipe_id' => 101, 'name' => 'Gula pasir', 'quantity' => 10, 'unit' => 'g'],
            ['recipe_id' => 102, 'name' => 'Kecap manis', 'quantity' => 1, 'unit' => 'botol'],
            ['recipe_id' => 102, 'name' => 'Bawang merah', 'quantity' => 1, 'unit' => 'kg'],
        ]),
        'test.supabase.co/rest/v1/shopping_list_items*' => function (Request $request) {
            if ($request->method() === 'GET') {
                return Http::response([]);
            }

            return Http::response(array_map(fn (int $i) => ['id' => $i], range(1, count($request->data()))), 201);
        },
    ]);

    $this->withSession(supabaseSession())
        ->from(route('shopping.index'))
        ->post('/menu/belanja')
        ->assertRedirect(route('shopping.index'))
        ->assertSessionHas('status', '3 bahan menu yang belum ada di kulkas ditambahkan ke daftar belanja.');

    // Resep 101 dijadwalkan 2 kali mulai hari ini (jadwal kemarin tidak dihitung); satuan berbeda tetap baris sendiri; gula pasir bumbu dasar.
    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && str_contains($request->url(), '/rest/v1/shopping_list_items')
        && array_map(fn (array $row): string => "{$row['name']} {$row['quantity']} {$row['unit']}", $request->data())
            === ['Bawang merah 10 buah', 'Kecap manis 1 botol', 'Bawang merah 1 kg']);
});
