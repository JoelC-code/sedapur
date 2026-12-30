<?php

use App\Models\FridgeScan;
use App\Models\ReceiptScan;
use App\Services\HouseholdService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'services.supabase.url' => 'https://test.supabase.co',
        'services.supabase.publishable_key' => 'sb_publishable_test',
    ]);
    Http::preventStrayRequests();
});

it('creates a household with a chosen fridge capacity and lets only the owner update it', function () {
    Http::fake([
        'test.supabase.co/rest/v1/households*' => function (Request $request) {
            if ($request->method() === 'POST') {
                return Http::response([['id' => 11, 'name' => 'Kos Kenanga', 'fridge_capacity' => 150]], 201);
            }

            return Http::response([['id' => 11]]);
        },
        'test.supabase.co/rest/v1/rpc/household_invite_code' => Http::response(json_encode('KN77GA')),
    ]);

    $this->withSession(supabaseSession(household: null))
        ->post('/rumah', ['name' => 'Kos Kenanga', 'fridge_capacity' => '150'])
        ->assertRedirect(route('dashboard'))
        ->assertSessionHas('household.fridge_capacity', 150);

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->data() === ['name' => 'Kos Kenanga', 'fridge_capacity' => 150]);

    $this->withSession(supabaseSession(['id' => 11, 'name' => 'Kos Kenanga', 'invite_code' => 'KN77GA', 'role' => 'owner', 'fridge_capacity' => 150]))
        ->patch('/rumah/kapasitas', ['fridge_capacity' => '80'])
        ->assertRedirect(route('household.settings'))
        ->assertSessionHas('household.fridge_capacity', 80)
        ->assertSessionHas('status', 'Kapasitas kulkas diperbarui menjadi 80 bahan.');

    $this->withSession(supabaseSession(['id' => 11, 'name' => 'Kos Kenanga', 'invite_code' => null, 'role' => 'member', 'fridge_capacity' => 80]))
        ->patch('/rumah/kapasitas', ['fridge_capacity' => '200'])
        ->assertForbidden();
});

it('shows the used and max capacity on the fridge page regardless of item units', function () {
    Http::fake([
        'test.supabase.co/rest/v1/household_members*' => Http::response([]),
        'test.supabase.co/rest/v1/fridges*' => Http::response([]),
        'test.supabase.co/rest/v1/food_items*' => Http::response([
            ['id' => 1, 'name' => 'Beras', 'category' => 'kemasan', 'quantity' => 5000, 'unit' => 'g', 'weight_grams' => 5000, 'price' => 70000, 'purchased_at' => '2026-12-01', 'expires_at' => '2027-03-01', 'input_source' => 'manual', 'status' => 'tersedia', 'added_by' => null],
            ['id' => 2, 'name' => 'Bayam', 'category' => 'sayur', 'quantity' => 2, 'unit' => 'ikat', 'weight_grams' => 300, 'price' => 6000, 'purchased_at' => '2026-12-01', 'expires_at' => '2026-12-05', 'input_source' => 'manual', 'status' => 'tersedia', 'added_by' => null],
        ]),
    ]);

    // 5000 g beras + 2 ikat bayam tetap dihitung 2 entri bahan aktif dari kapasitas 150.
    $this->withSession(supabaseSession(['id' => 1, 'name' => 'Kos Melati', 'invite_code' => 'MLT72K', 'role' => 'owner', 'fridge_capacity' => 150]))
        ->get('/kulkas')
        ->assertOk()
        ->assertSee('Kapasitas kulkas · Terpakai 2/150 bahan')
        ->assertSee('Menampilkan 2 bahan di kulkas · Kapasitas terpakai 2/150');
});

it('blocks manual item input when the fridge capacity is already full', function () {
    Http::fake([
        'test.supabase.co/rest/v1/households*' => Http::response([[
            'fridge_capacity' => 2,
            'food_items' => [['status' => 'tersedia'], ['status' => 'tersedia'], ['status' => 'dimasak']],
        ]]),
    ]);

    $this->withSession(supabaseSession(['id' => 1, 'name' => 'Kos Melati', 'invite_code' => 'MLT72K', 'role' => 'owner', 'fridge_capacity' => 2]))
        ->from('/items/manual')
        ->post('/kulkas', [
            'name' => 'Telur ayam',
            'category' => 'susu_telur',
            'quantity' => '6',
            'unit' => 'butir',
            'purchased_at' => '2026-12-03',
            'expires_at' => '2026-12-10',
        ])
        ->assertRedirect('/items/manual')
        ->assertSessionHasInput('name', 'Telur ayam')
        ->assertSessionHas('status', 'Kapasitas kulkas sudah penuh (2/2 bahan). Masak, habiskan, atau keluarkan bahan lama terlebih dahulu.');

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/rest/v1/rpc/add_food_items'));
});

it('blocks receipt and fridge scan saves when selected items exceed remaining capacity', function () {
    $usedItems = array_fill(0, 149, ['status' => 'tersedia']);

    Http::fake([
        'test.supabase.co/rest/v1/households*' => Http::response([[
            'fridge_capacity' => 150,
            'food_items' => $usedItems,
        ]]),
    ]);

    $receiptScan = ReceiptScan::create([
        'user_id' => '00000000-0000-4000-8000-00000000000a',
        'household_id' => 1,
        'status' => 'completed',
        'result' => [
            'store_name' => 'Supermarket',
            'items' => [
                ['name' => 'Bayam', 'quantity' => 1, 'unit' => 'ikat', 'unit_price' => 4000, 'total_price' => 4000, 'is_food' => true],
                ['name' => 'Tahu', 'quantity' => 4, 'unit' => 'buah', 'unit_price' => 1000, 'total_price' => 4000, 'is_food' => true],
            ],
        ],
    ]);

    $fridgeScan = FridgeScan::create([
        'user_id' => '00000000-0000-4000-8000-00000000000a',
        'household_id' => 1,
        'status' => 'completed',
        'result' => [
            'items' => [
                ['name' => 'Tempe', 'quantity' => 1, 'unit' => 'bungkus', 'is_food' => true],
                ['name' => 'Susu', 'quantity' => 1, 'unit' => 'kotak', 'is_food' => true],
            ],
        ],
    ]);

    $session = supabaseSession(['id' => 1, 'name' => 'Kos Melati', 'invite_code' => 'MLT72K', 'role' => 'owner', 'fridge_capacity' => 150]);
    $expectedError = 'Kapasitas yang terpakai adalah 149 dari 150. Bahan yang dapat dimasukkan ke dalam kulkas adalah maksimal 1 bahan (kamu memilih 2 bahan).';

    $this->withSession($session)
        ->from(route('scan.review', $receiptScan))
        ->post(route('scan.save', $receiptScan), ['items' => [
            ['selected' => '1', 'name' => 'Bayam', 'quantity' => '1', 'unit_price' => '4000', 'unit' => 'ikat', 'category' => 'sayur', 'purchased_at' => '2026-12-03', 'expires_at' => '2026-12-08'],
            ['selected' => '1', 'name' => 'Tahu', 'quantity' => '4', 'unit_price' => '1000', 'unit' => 'buah', 'category' => 'lainnya', 'purchased_at' => '2026-12-03', 'expires_at' => '2026-12-10'],
        ]])
        ->assertRedirect(route('scan.review', $receiptScan))
        ->assertSessionHasErrors(['items' => $expectedError])
        ->assertSessionHasInput('items.0.name', 'Bayam');

    $this->withSession($session)
        ->from(route('fridge-scan.review', $fridgeScan))
        ->post(route('fridge-scan.save', $fridgeScan), ['items' => [
            ['selected' => '1', 'name' => 'Tempe', 'quantity' => '1', 'unit_price' => '0', 'unit' => 'bungkus', 'category' => 'lainnya', 'purchased_at' => '2026-12-03', 'expires_at' => '2026-12-10'],
            ['selected' => '1', 'name' => 'Susu', 'quantity' => '1', 'unit_price' => '0', 'unit' => 'kotak', 'category' => 'susu_telur', 'purchased_at' => '2026-12-03', 'expires_at' => '2026-12-10'],
        ]])
        ->assertRedirect(route('fridge-scan.review', $fridgeScan))
        ->assertSessionHasErrors(['items' => $expectedError]);

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/rest/v1/rpc/add_food_items'));
});

it('shows the capacity of the opened fridge and the total of all fridges', function () {
    Http::fake([
        'test.supabase.co/rest/v1/household_members*' => Http::response([]),
        'test.supabase.co/rest/v1/fridges*' => Http::response([['id' => 7, 'name' => 'Kulkas lt1', 'capacity' => 20], ['id' => 8, 'name' => 'Kulkas lt2', 'capacity' => 10]]),
        'test.supabase.co/rest/v1/food_items*' => Http::response([]),
        'test.supabase.co/rest/v1/households*' => Http::response([[
            'fridge_capacity' => 20,
            'fridges' => [['id' => 7, 'capacity' => 20], ['id' => 8, 'capacity' => 10]],
            'food_items' => [
                ['status' => 'tersedia', 'fridge_id' => 7],
                ['status' => 'tersedia', 'fridge_id' => 8],
                ['status' => 'tersedia', 'fridge_id' => 8],
                ['status' => 'dimasak', 'fridge_id' => 8],
            ],
        ]]),
    ]);

    $this->withSession(supabaseSession())->get('/kulkas?kulkas=8')
        ->assertOk()
        ->assertSee('Kapasitas Kulkas lt2 · Terpakai 2/10 bahan');

    $this->withSession(supabaseSession())->get('/kulkas')
        ->assertOk()
        ->assertSee('Kapasitas semua kulkas · Terpakai 3/30 bahan');
});

it('shows the total of all fridge capacities on the dashboard', function () {
    Http::fake([
        'test.supabase.co/rest/v1/households*' => Http::response([[
            'fridge_capacity' => 50,
            'fridges' => [['id' => 7, 'capacity' => 20], ['id' => 8, 'capacity' => 10]],
            'food_items' => [],
        ]]),
        '*' => Http::response([]),
    ]);

    $this->withSession(supabaseSession())->get('/')
        ->assertOk()
        ->assertSee('0/30')
        ->assertDontSee('0/50');
});

it('blocks manual input into a full fridge even when the household has room', function () {
    Http::fake([
        'test.supabase.co/rest/v1/households*' => Http::response([[
            'fridge_capacity' => 50,
            'fridges' => [['id' => 7, 'capacity' => 20], ['id' => 8, 'capacity' => 1]],
            'food_items' => [['status' => 'tersedia', 'fridge_id' => 8]],
        ]]),
    ]);

    $this->withSession(supabaseSession())->from('/items/manual')
        ->post('/kulkas', [
            'name' => 'Telur ayam', 'category' => 'susu_telur', 'quantity' => '6', 'unit' => 'butir',
            'purchased_at' => '2026-12-03', 'expires_at' => '2026-12-10', 'fridge_id' => '8',
        ])
        ->assertRedirect('/items/manual')
        ->assertSessionHas('status', 'Kapasitas kulkas sudah penuh (1/1 bahan). Masak, habiskan, atau keluarkan bahan lama terlebih dahulu.');

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/rest/v1/rpc/add_food_items'));
});

it('shows the capacity of the fridge chosen in "Simpan di" on the scan review', function () {
    Http::fake([
        'test.supabase.co/rest/v1/households*' => Http::response([[
            'fridge_capacity' => 50,
            'fridges' => [['id' => 7, 'capacity' => 20], ['id' => 8, 'capacity' => 10]],
            'food_items' => [
                ['status' => 'tersedia', 'fridge_id' => 7],
                ['status' => 'tersedia', 'fridge_id' => 8],
                ['status' => 'tersedia', 'fridge_id' => 8],
            ],
        ]]),
        'test.supabase.co/rest/v1/fridges*' => Http::response([['id' => 7, 'name' => 'Kulkas lt1', 'capacity' => 20], ['id' => 8, 'name' => 'Kulkas lt2', 'capacity' => 10]]),
    ]);

    $scan = ReceiptScan::create([
        'user_id' => '00000000-0000-4000-8000-00000000000a',
        'household_id' => 1,
        'status' => 'completed',
        'result' => ['items' => [['name' => 'Bayam', 'quantity' => 1, 'unit' => 'ikat', 'unit_price' => 4000, 'is_food' => true]]],
    ]);

    $this->withSession([...supabaseSession(), 'last_fridge_id' => 8])->get(route('scan.review', $scan))
        ->assertOk()
        ->assertSeeInOrder(['Kapasitas', 'Kulkas lt2', 'terpakai', '2/10', 'Dapat dimasukkan maks. 8 bahan'], false);
});

it('shows members the capacity the owner just changed instead of the one in their session', function () {
    app()->bind(HouseholdService::class);
    Http::fake([
        'test.supabase.co/rest/v1/household_members*' => Http::response([
            ['role' => 'member', 'households' => ['id' => 1, 'name' => 'Kos Melati', 'fridge_capacity' => 80]],
        ]),
        '*' => Http::response([]),
    ]);

    $this->withSession(supabaseSession(['id' => 1, 'name' => 'Kos Melati', 'invite_code' => null, 'role' => 'member', 'fridge_capacity' => 50]))
        ->get('/kulkas')
        ->assertOk()
        ->assertSee('0/80')
        ->assertDontSee('0/50');
});

it('lets members add to a fridge with room even when the total of all fridges is full', function () {
    Http::fake([
        'test.supabase.co/rest/v1/households*' => Http::response([[
            'fridge_capacity' => 50,
            'fridges' => [['id' => 7, 'capacity' => 2], ['id' => 8, 'capacity' => 1]],
            'food_items' => array_fill(0, 3, ['status' => 'tersedia', 'fridge_id' => null]),
        ]]),
        'test.supabase.co/rest/v1/fridges*' => Http::response([['id' => 7, 'name' => 'Kulkas lt1', 'capacity' => 2], ['id' => 8, 'name' => 'Kulkas baru', 'capacity' => 1]]),
        '*' => Http::response([]),
    ]);

    $this->withSession(supabaseSession())->get('/kulkas')
        ->assertOk()
        ->assertSee('Terpakai 3/3 bahan')
        ->assertDontSee(' disabled>', false);

    $this->withSession(supabaseSession())->get('/items/manual?kulkas=8')
        ->assertOk()
        ->assertSeeInOrder(['Kulkas baru', 'terpakai', '0/1', 'Dapat dimasukkan maks. 1 bahan'])
        ->assertDontSee(' disabled>', false);
});

it('disables adding when a household without fridges is full', function (string $url) {
    Http::fake([
        'test.supabase.co/rest/v1/households*' => Http::response([['fridge_capacity' => 1, 'fridges' => [], 'food_items' => [['status' => 'tersedia', 'fridge_id' => null]]]]),
        '*' => Http::response([]),
    ]);

    $this->withSession(supabaseSession())->get($url)
        ->assertOk()
        ->assertSee(' disabled>', false);
})->with(['/kulkas?status=dimasak', '/items/manual']);
