<?php

use App\Jobs\ProcessFridgeScan;
use App\Jobs\ProcessReceiptScan;
use App\Models\FridgeScan;
use App\Models\ReceiptScan;
use App\Services\FoodItemService;
use App\Services\GeminiFridgeService;
use App\Services\GeminiReceiptService;
use App\Services\NutritionLookupService;
use App\Support\DemoData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'services.supabase.url' => 'https://test.supabase.co',
        'services.supabase.publishable_key' => 'sb_publishable_test',
    ]);
    Http::preventStrayRequests();
    Http::fake([
        'test.supabase.co/rest/v1/household_members*' => Http::response([
            ['user_id' => '00000000-0000-4000-8000-00000000000a', 'role' => 'owner', 'joined_at' => '2026-11-12T08:00:00+00:00', 'profiles' => ['full_name' => 'Hans Vere Liem']],
        ]),
        'test.supabase.co/rest/v1/households*' => Http::response([
            ['fridge_capacity' => 50, 'food_items' => []],
        ]),
        'test.supabase.co/rest/v1/food_items*' => Http::response([['id' => 21]], 201),
        'test.supabase.co/rest/v1/rpc/add_food_items' => fn (Request $request) => Http::response(range(21, 20 + count($request['p_items']))),
        'test.supabase.co/rest/v1/fridges*' => Http::response([['id' => 7, 'name' => 'Kulkas lt1'], ['id' => 8, 'name' => 'Kulkas lt2']]),
    ]);
});

/** Scan selesai milik user di supabaseSession(): satu bahan makanan dan satu barang non-makanan. */
function completedScan(string $userId = '00000000-0000-4000-8000-00000000000a'): ReceiptScan
{
    return ReceiptScan::create([
        'user_id' => $userId,
        'household_id' => 1,
        'status' => 'completed',
        'result' => [
            'store_name' => 'Toko Maju',
            'purchase_date' => '2026-11-19',
            'total' => 18000,
            'items' => [
                ['name' => 'Bayam hijau', 'quantity' => 2, 'unit' => 'ikat', 'unit_price' => 3000, 'total_price' => 6000, 'is_food' => true, 'nutrition' => null],
                ['name' => 'Sabun cuci', 'quantity' => 1, 'unit' => 'buah', 'unit_price' => 12000, 'total_price' => 12000, 'is_food' => false, 'nutrition' => null],
            ],
        ],
    ]);
}

function completedFridgeScan(string $userId = '00000000-0000-4000-8000-00000000000a'): FridgeScan
{
    return FridgeScan::create([
        'user_id' => $userId,
        'household_id' => 1,
        'status' => 'completed',
        'result' => [
            'items' => [
                ['name' => 'Beras', 'quantity' => 2, 'unit' => 'kg', 'is_food' => true, 'nutrition' => null],
            ],
        ],
    ]);
}

/** Isian form untuk bahan makanan (indeks 0) yang dicentang. */
function scannedFoodInput(array $overrides = []): array
{
    return [
        'selected' => '1', 'name' => 'Bayam hijau', 'quantity' => '2', 'unit_price' => '3000', 'unit' => 'ikat',
        'category' => 'sayur', 'purchased_at' => '2026-11-19', 'expires_at' => '2026-11-24',
        ...$overrides,
    ];
}

it('shows scanned items with the unit list and leaves non-food items unticked but tickable', function () {
    $response = $this->withSession(supabaseSession())->get(route('scan.review', completedScan()))
        ->assertOk()
        ->assertSee('value="Bayam hijau"', false)
        ->assertSee('name="items[0][purchased_at]" value="2026-11-19"', false)
        ->assertSee('name="items[1][quantity]"', false)
        ->assertSee('Ditandai bukan bahan makanan')
        ->assertSee('Simpan <span data-receipt-count>1</span> bahan', false)
        ->assertDontSee('disabled');

    foreach (FoodItemService::UNITS as $unit) {
        $response->assertSee('<option value="'.$unit.'"', false);
    }
});

it('shows price, expiry, details and an empty nutrition card for fridge scans', function () {
    $this->withSession(supabaseSession())
        ->get(route('fridge-scan.review', completedFridgeScan()))
        ->assertOk()
        ->assertSee('Jumlah')
        ->assertSee('Harga satuan (Rp)')
        ->assertSee('Satuan')
        ->assertSee('Kedaluwarsa')
        ->assertSee('Detail info')
        ->assertSee('Informasi Gizi')
        ->assertSee('Informasi Gizi tidak ditemukan');
});

it('leaves a fridge scan item unticked when the fridge already has it', function () {
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake([
        'test.supabase.co/rest/v1/household_members*' => Http::response([]),
        'test.supabase.co/rest/v1/households*' => Http::response([['fridge_capacity' => 50, 'food_items' => []]]),
        'test.supabase.co/rest/v1/fridges*' => Http::response([]),
        'test.supabase.co/rest/v1/food_items*' => Http::response([[
            'id' => 3, 'name' => 'beras ', 'category' => 'lainnya', 'quantity' => 1, 'initial_quantity' => 1, 'unit' => 'kg',
            'weight_grams' => null, 'price' => null, 'purchased_at' => '2026-11-10', 'expires_at' => '2027-01-10',
            'input_source' => 'manual', 'status' => 'tersedia', 'added_by' => null, 'fridge_id' => null,
        ]]),
    ]);

    $this->withSession(supabaseSession())
        ->get(route('fridge-scan.review', completedFridgeScan()))
        ->assertOk()
        ->assertSee('Sudah ada di kulkas')
        ->assertSee('Simpan <span data-receipt-count>0</span> bahan', false);
});

it('saves the entered unit price and purchase date for fridge scans', function () {
    $scan = completedFridgeScan();

    $this->withSession(supabaseSession())
        ->post(route('fridge-scan.save', $scan), ['items' => [[
            'selected' => '1',
            'name' => 'Beras',
            'quantity' => '2',
            'unit_price' => '2500',
            'unit' => 'kg',
            'category' => 'lainnya',
            'purchased_at' => '2026-11-19',
            'expires_at' => '2026-11-26',
        ]]])
        ->assertRedirect(route('fridge.index'))
        ->assertSessionHas('status', '1 bahan berhasil disimpan ke kulkas.');

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && str_contains($request->url(), '/rest/v1/rpc/add_food_items')
        && $request['p_items'][0]['name'] === 'Beras'
        && $request['p_items'][0]['price'] === 5000
        && $request['p_items'][0]['purchased_at'] === '2026-11-19'
        && $request['p_items'][0]['input_source'] === 'scan_kulkas');
});

it('does not restore the AI unit price when it is cleared for a fridge scan', function () {
    $scan = completedFridgeScan();
    $scan->update(['result' => [
        'items' => [[
            'name' => 'Beras',
            'quantity' => 2,
            'unit' => 'kg',
            'unit_price' => 2500,
            'is_food' => true,
        ]],
    ]]);

    $this->withSession(supabaseSession())
        ->post(route('fridge-scan.save', $scan), ['items' => [[
            'selected' => '1',
            'name' => 'Beras',
            'quantity' => '2',
            'unit_price' => '',
            'unit' => 'kg',
            'category' => 'lainnya',
            'purchased_at' => '2026-11-19',
            'expires_at' => '2026-11-26',
        ]]])
        ->assertRedirect(route('fridge.index'));

    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/rest/v1/rpc/add_food_items')
        && $request['p_items'][0]['price'] === null);
});

it('requires a quantity instead of restoring the AI quantity when cleared for a fridge scan', function () {
    $scan = completedFridgeScan();

    $this->withSession(supabaseSession())
        ->from(route('fridge-scan.review', $scan))
        ->post(route('fridge-scan.save', $scan), ['items' => [[
            'selected' => '1',
            'name' => 'Beras',
            'quantity' => '',
            'unit_price' => '',
            'unit' => 'kg',
            'category' => 'lainnya',
            'purchased_at' => '2026-11-19',
            'expires_at' => '2026-11-26',
        ]]])
        ->assertRedirect(route('fridge-scan.review', $scan))
        ->assertSessionHasErrors('items.0.quantity');

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/rest/v1/rpc/add_food_items'));
});

it('saves a checked food item to the household fridge as a scanned item', function () {
    $scan = completedScan();

    $this->withSession(supabaseSession())
        ->post(route('scan.save', $scan), ['items' => [scannedFoodInput()]])
        ->assertRedirect(route('fridge.index'))
        ->assertSessionHas('status', '1 bahan berhasil disimpan ke kulkas.');

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && str_contains($request->url(), '/rest/v1/rpc/add_food_items')
        && $request->hasHeader('Authorization', 'Bearer user-access-token')
        && $request['p_items'][0]['household_id'] === 1
        && $request['p_items'][0]['name'] === 'Bayam hijau'
        && $request['p_items'][0]['price'] === 6000
        && $request['p_items'][0]['input_source'] === 'scan_struk');
    Http::assertSentCount(2);
});

it('does not restore extracted price or weight when cleared for a receipt scan', function () {
    $scan = completedScan();
    $scan->update(['result' => [
        ...$scan->result,
        'items' => [[
            'name' => 'Bayam hijau',
            'quantity' => 2,
            'unit' => 'ikat',
            'unit_price' => 3000,
            'weight_grams' => 500,
            'is_food' => true,
        ]],
    ]]);

    $this->withSession(supabaseSession())
        ->post(route('scan.save', $scan), ['items' => [[
            'selected' => '1',
            'name' => 'Bayam hijau',
            'quantity' => '2',
            'unit_price' => '',
            'weight_grams' => '',
            'unit' => 'ikat',
            'category' => 'sayur',
            'purchased_at' => '2026-11-19',
            'expires_at' => '2026-11-24',
        ]]])
        ->assertRedirect(route('fridge.index'));

    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/rest/v1/rpc/add_food_items')
        && $request['p_items'][0]['price'] === null
        && $request['p_items'][0]['weight_grams'] === null);
});

it('does not save the same scan twice after going back', function () {
    $scan = completedScan();
    $session = supabaseSession();

    $this->withSession($session)->post(route('scan.save', $scan), ['items' => [scannedFoodInput()]]);

    $this->withSession($session)->post(route('scan.save', $scan), ['items' => [scannedFoodInput()]])
        ->assertRedirect(route('fridge.index'))
        ->assertSessionHas('status', 'Hasil scan ini sudah disimpan.');
    $this->withSession($session)->get(route('scan.review', $scan))
        ->assertRedirect(route('fridge.index'));

    Http::assertSentCount(2);
});

it('defaults the fridge picker to the last opened fridge and saves into it', function () {
    $scan = completedScan();

    $this->withSession(supabaseSession() + ['last_fridge_id' => 8])->get(route('scan.review', $scan))
        ->assertOk()
        ->assertSee('<option value="8" selected', false);

    $this->withSession(supabaseSession())
        ->post(route('scan.save', $scan), ['items' => [scannedFoodInput()], 'fridge_id' => '8'])
        ->assertRedirect(route('fridge.index', ['kulkas' => 8]));

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && str_contains($request->url(), '/rest/v1/rpc/add_food_items')
        && $request['p_items'][0]['fridge_id'] === 8);
});

it('fills a missing unit price, fixes a package size read as quantity and keeps only known categories', function () {
    Http::fake(['storage.test/*' => Http::response('image-bytes')]);
    $scan = ReceiptScan::create(['user_id' => '00000000-0000-4000-8000-00000000000a', 'household_id' => 1, 'status' => 'processing', 'image_path' => '1/struk.jpg']);
    $gemini = Mockery::mock(GeminiReceiptService::class);
    $gemini->shouldReceive('extract')->andReturn(['total' => 9000, 'items' => [
        ['name' => 'Es Teh', 'quantity' => 2, 'unit' => null, 'unit_price' => null, 'total_price' => 9000, 'category' => 'minuman', 'is_food' => false],
        ['name' => 'Bayam', 'quantity' => 1, 'unit' => 'ikat', 'unit_price' => 3000, 'total_price' => 3000, 'category' => 'sayur', 'is_food' => false],
        ['name' => 'Fruit Tea Apple', 'quantity' => 500, 'unit' => 'ml', 'unit_price' => 7000, 'total_price' => 3500000, 'category' => 'kemasan', 'is_food' => false],
    ]]);

    (new ProcessReceiptScan($scan->id, 'https://storage.test/struk.jpg'))->handle($gemini, Mockery::mock(NutritionLookupService::class));

    $items = $scan->fresh()->result['items'];
    expect($items[0])->toMatchArray(['unit_price' => 4500, 'total_price' => 9000, 'category' => 'lainnya', 'unit' => 'buah'])
        ->and($items[1])->toMatchArray(['unit_price' => 3000, 'category' => 'sayur'])
        ->and($items[2])->toMatchArray(['unit_price' => 14, 'total_price' => 7000]);
});

it('trusts the printed line total when the unit price does not add up', function () {
    Http::fake(['storage.test/*' => Http::response('image-bytes')]);
    $scan = ReceiptScan::create(['user_id' => '00000000-0000-4000-8000-00000000000a', 'household_id' => 1, 'status' => 'processing', 'image_path' => '1/struk.jpg']);
    $gemini = Mockery::mock(GeminiReceiptService::class);
    $gemini->shouldReceive('extract')->andReturn(['total' => 0, 'items' => [
        ['name' => 'Telur Ayam', 'quantity' => 10, 'unit' => 'butir', 'unit_price' => 28000, 'total_price' => 28000, 'category' => 'susu_telur', 'is_food' => false],
        ['name' => 'Tomat', 'quantity' => 0.25, 'unit' => 'kg', 'unit_price' => 5000, 'total_price' => 5000, 'category' => 'sayur', 'is_food' => false],
        ['name' => 'Daging Sapi', 'quantity' => 0.512, 'unit' => 'kg', 'unit_price' => 140000, 'total_price' => 71680, 'category' => 'daging', 'is_food' => false],
    ]]);

    (new ProcessReceiptScan($scan->id, 'https://storage.test/struk.jpg'))->handle($gemini, Mockery::mock(NutritionLookupService::class));

    $items = $scan->fresh()->result['items'];
    expect($items[0])->toMatchArray(['unit_price' => 2800, 'total_price' => 28000])
        ->and($items[1])->toMatchArray(['unit_price' => 20000, 'total_price' => 5000])
        ->and($items[2])->toMatchArray(['unit_price' => 140000, 'total_price' => 71680]);
});

it('fails a scan with no items at once instead of asking Gemini again', function (string $job, string $model, string $service) {
    Http::fake(['storage.test/*' => Http::response('image-bytes')]);
    $scan = $model::create(['user_id' => '00000000-0000-4000-8000-00000000000a', 'household_id' => 1, 'status' => 'processing', 'image_path' => '1/foto.jpg']);
    $gemini = Mockery::mock($service);
    $gemini->shouldReceive('extract')->once()->andReturn(['items' => []]);
    app()->instance($service, $gemini);
    config(['queue.default' => 'sync']);

    $job::dispatch($scan->id, 'https://storage.test/foto.jpg');

    expect($scan->fresh()->status)->toBe('failed');
})->with([
    'receipt' => [ProcessReceiptScan::class, ReceiptScan::class, GeminiReceiptService::class],
    'fridge' => [ProcessFridgeScan::class, FridgeScan::class, GeminiFridgeService::class],
]);

it('keeps every scanned item but stops nutrition lookups after one minute', function () {
    Http::fake(['storage.test/*' => Http::response('image-bytes')]);
    $scan = ReceiptScan::create(['user_id' => '00000000-0000-4000-8000-00000000000a', 'household_id' => 1, 'status' => 'processing', 'image_path' => '1/struk.jpg']);
    $gemini = Mockery::mock(GeminiReceiptService::class);
    $gemini->shouldReceive('extract')->andReturn(['purchase_date' => null, 'total' => 0, 'items' => [
        ['name' => 'Bayam', 'quantity' => 1, 'unit' => 'ikat', 'unit_price' => 3000, 'total_price' => 3000, 'category' => 'sayur', 'is_food' => true],
        ['name' => 'Tahu', 'quantity' => 4, 'unit' => 'buah', 'unit_price' => 1000, 'total_price' => 4000, 'category' => 'lainnya', 'is_food' => true],
    ]]);
    $lookups = [];
    $nutrition = Mockery::mock(NutritionLookupService::class);
    $nutrition->shouldReceive('search')->andReturnUsing(function (string $name) use (&$lookups) {
        $lookups[] = $name;
        $this->travel(61)->seconds();

        return ['status' => 'success', 'data' => ['calories' => 23]];
    });

    (new ProcessReceiptScan($scan->id, 'https://storage.test/struk.jpg'))->handle($gemini, $nutrition);

    $items = $scan->fresh()->result['items'];
    expect($lookups)->toBe(['Bayam'])
        ->and($items)->toHaveCount(2)
        ->and($items[0]['nutrition']['data']['calories'])->toBe(23)
        ->and($items[1]['name'])->toBe('Tahu')
        ->and($items[1]['nutrition'])->toBeNull();
});

it('keeps only a plausible purchase date from the receipt', function (string $date, bool $kept) {
    $this->travelTo(Carbon::parse('2026-12-22 10:00', 'Asia/Jakarta'));
    Http::fake(['storage.test/*' => Http::response('image-bytes')]);
    $scan = ReceiptScan::create(['user_id' => '00000000-0000-4000-8000-00000000000a', 'household_id' => 1, 'status' => 'processing', 'image_path' => '1/struk.jpg']);
    $gemini = Mockery::mock(GeminiReceiptService::class);
    $gemini->shouldReceive('extract')->andReturn(['purchase_date' => $date, 'total' => 0, 'items' => [
        ['name' => 'Sabun', 'quantity' => 1, 'unit' => 'buah', 'unit_price' => 5000, 'total_price' => 5000, 'is_food' => false],
    ]]);

    (new ProcessReceiptScan($scan->id, 'https://storage.test/struk.jpg'))->handle($gemini, Mockery::mock(NutritionLookupService::class));

    expect($scan->fresh()->result['purchase_date'])->toBe($kept ? $date : null);
})->with([
    'yesterday' => ['2026-12-21', true],
    'misread year in the future' => ['2062-12-17', false],
    'misread year in the past' => ['2025-12-17', false],
    'impossible day' => ['2026-02-31', false],
    'not iso' => ['17/12/26', false],
]);

it('limits scanned units and categories to the ones the app knows through the response schema', function (string $service) {
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [[
        'content' => ['parts' => [['text' => '{"items": []}']]],
    ]]])]);

    app($service)->extract('image-bytes', 'image/jpeg');

    Http::assertSent(function (Request $request): bool {
        $item = $request['generationConfig']['responseSchema']['properties']['items']['items'] ?? [];

        return ($item['properties']['unit']['enum'] ?? null) === FoodItemService::UNITS
            && ($item['properties']['category']['enum'] ?? null) === array_keys(DemoData::CATEGORIES);
    });
})->with([GeminiReceiptService::class, GeminiFridgeService::class]);

it('describes every category to Gemini so scans do not fall back to a wrong shelf life', function () {
    expect(array_keys(FoodItemService::CATEGORY_GUIDE))->toEqual(array_keys(DemoData::CATEGORIES))
        ->and(array_keys(FoodItemService::SHELF_DAYS))->toEqual(array_keys(DemoData::CATEGORIES));
});

it('never sends unchecked items', function () {
    $scan = completedScan();

    $this->withSession(supabaseSession())
        ->from(route('scan.review', $scan))
        ->post(route('scan.save', $scan), ['items' => [
            scannedFoodInput(['selected' => null]),
            ['name' => 'Sabun cuci', 'quantity' => '1', 'unit_price' => '12000', 'unit' => 'buah', 'expires_at' => '2026-12-01'],
        ]])
        ->assertRedirect(route('scan.review', $scan))
        ->assertSessionHasErrors('items')
        ->assertSessionHasInput('items.0.name', 'Bayam hijau');

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/rest/v1/rpc/add_food_items'));
});

it('saves an item Gemini marked as non-food once the user ticks it', function () {
    $scan = completedScan();

    $this->withSession(supabaseSession())
        ->post(route('scan.save', $scan), ['items' => [
            scannedFoodInput(['selected' => null]),
            ['selected' => '1', 'name' => 'Es Krim Coklat', 'quantity' => '1', 'unit_price' => '12000', 'unit' => 'buah', 'category' => 'kemasan', 'purchased_at' => '2026-11-19', 'expires_at' => '2026-12-01'],
        ]])
        ->assertRedirect(route('fridge.index'))
        ->assertSessionHas('status', '1 bahan berhasil disimpan ke kulkas.');

    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/rest/v1/rpc/add_food_items')
        && count($request['p_items']) === 1
        && $request['p_items'][0]['name'] === 'Es Krim Coklat'
        && $request['p_items'][0]['price'] === 12000);
});

it('keeps the edits of the user after a validation error', function () {
    $this->withSession([...supabaseSession(), '_old_input' => ['items' => [scannedFoodInput(['name' => 'Bayam merah', 'quantity' => '1.5', 'selected' => null])]]])
        ->get(route('scan.review', completedScan()))
        ->assertOk()
        ->assertSee('value="Bayam merah"', false)
        ->assertSee('value="1.5"', false)
        ->assertSee('Simpan <span data-receipt-count>0</span> bahan', false);
});

it('keeps the scanned quantity, unit and weight as the base for rescaling the weight after a validation error', function (?string $oldWeight) {
    $scan = completedScan();
    $result = $scan->result;
    $result['items'][0]['weight_grams'] = 500;
    $scan->update(['result' => $result]);

    $this->withSession([...supabaseSession(), '_old_input' => ['items' => [scannedFoodInput(['quantity' => '4', 'unit' => 'bungkus', 'weight_grams' => $oldWeight])]]])
        ->get(route('scan.review', $scan))
        ->assertOk()
        ->assertSee('name="items[0][weight_grams]" value="'.$oldWeight.'"', false)
        ->assertSee('data-base-weight="500" data-base-quantity="2" data-base-unit="ikat"', false)
        ->assertSee('data-base-weight="" data-base-quantity="1" data-base-unit="buah"', false);
})->with(['rescaled' => '1000', 'cleared by the user' => null]);

it('forbids saving a receipt scan after switching to another household', function () {
    $scan = completedScan();

    $this->withSession(supabaseSession(['id' => 2, 'name' => 'Rumah lain', 'role' => 'member', 'fridge_capacity' => 50]))
        ->post(route('scan.save', $scan), ['items' => [scannedFoodInput()]])
        ->assertForbidden();

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/rest/v1/rpc/add_food_items'));
});

it('saves all selected items in one all-or-nothing request', function () {
    $scan = completedScan();
    $scan->update(['result' => [...$scan->result, 'items' => [
        $scan->result['items'][0],
        ['name' => 'Tahu putih', 'quantity' => 4, 'unit' => 'buah', 'unit_price' => 1000, 'is_food' => true, 'nutrition' => null],
    ]]]);

    $this->withSession(supabaseSession())
        ->post(route('scan.save', $scan), ['items' => [
            scannedFoodInput(),
            scannedFoodInput(['name' => 'Tahu putih', 'quantity' => '4', 'unit' => 'buah', 'category' => 'lainnya']),
        ]])
        ->assertRedirect(route('fridge.index'));

    // Satu request berisi dua baris: tidak ada lagi bahan yang tersimpan sebagian.
    $inserts = Http::recorded(fn (Request $request) => $request->method() === 'POST'
        && str_contains($request->url(), '/rest/v1/rpc/add_food_items'));
    expect($inserts)->toHaveCount(1)
        ->and($inserts->first()[0]->data())->toHaveCount(2);
});

it('forbids viewing or saving a scan that belongs to another user', function () {
    $scan = completedScan('00000000-0000-4000-8000-0000000000bb');

    $this->withSession(supabaseSession())->get(route('scan.review', $scan))->assertForbidden();
    $this->withSession(supabaseSession())->post(route('scan.save', $scan), ['items' => [scannedFoodInput()]])->assertForbidden();

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/rest/v1/rpc/add_food_items'));
});

it('writes the nutrition serving size once', function (array $serving, string $text) {
    $scan = completedScan();
    $result = $scan->result;
    $result['items'][0]['nutrition'] = ['status' => 'success', 'data' => ['name' => 'Bayam', 'calories' => 23, 'protein' => 2.9, 'carbohydrates' => 3.6, 'fat' => 0.4, ...$serving]];
    $scan->update(['result' => $result]);

    $this->withSession(supabaseSession())->get(route('scan.review', $scan))->assertOk()->assertSee($text);
})->with([
    'FatSecret per 100 g' => [['metric_serving_amount' => 100, 'metric_serving_unit' => '100g', 'data_source' => 'fatsecret'], '· Per 100g'],
    'FatSecret per cangkir' => [['metric_serving_amount' => 100, 'metric_serving_unit' => '1 cup', 'data_source' => 'fatsecret'], '· Per 1 cup'],
    'TKPI' => [['metric_serving_amount' => 100, 'metric_serving_unit' => 'g', 'data_source' => 'tkpi'], '· Per 100 g'],
]);

it('escapes the store name once and falls back to an existing fridge', function () {
    $scan = completedScan();
    $scan->update(['result' => [...$scan->result, 'store_name' => 'Toko A & B']]);

    $this->withSession(supabaseSession() + ['last_fridge_id' => 99])->get(route('scan.review', $scan))
        ->assertOk()
        ->assertSee('Toko A &amp; B', false)
        ->assertDontSee('&amp;amp;', false)
        ->assertSee('selected data-capacity', false);
});
