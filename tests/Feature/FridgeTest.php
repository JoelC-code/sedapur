<?php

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

function fridgeRow(array $overrides = []): array
{
    return [
        'id' => 3, 'name' => 'Susu UHT', 'category' => 'susu_telur', 'quantity' => 1000, 'unit' => 'ml',
        'weight_grams' => null, 'price' => 20000, 'purchased_at' => '2026-11-18', 'expires_at' => now('Asia/Jakarta')->addDays(2)->toDateString(),
        'input_source' => 'manual', 'status' => 'tersedia', 'added_by' => '00000000-0000-4000-8000-00000000000a',
        ...$overrides,
    ];
}

function fakeMembersAnd(array $foodItems): void
{
    Http::fake([
        'test.supabase.co/rest/v1/household_members*' => Http::response([
            ['user_id' => '00000000-0000-4000-8000-00000000000a', 'role' => 'owner', 'joined_at' => '2026-11-12T08:00:00+00:00', 'profiles' => ['full_name' => 'Hans Vere Liem']],
        ]),
        'test.supabase.co/rest/v1/households*' => Http::response([
            ['fridge_capacity' => 50, 'food_items' => []],
        ]),
        'test.supabase.co/rest/v1/food_items*' => Http::sequence($foodItems),
        'test.supabase.co/rest/v1/fridges*' => Http::response([]),
    ]);
}

it('filters the fridge page by one fridge of the household', function () {
    Http::fake([
        'test.supabase.co/rest/v1/household_members*' => Http::response([]),
        'test.supabase.co/rest/v1/households*' => Http::response([['fridge_capacity' => 50, 'food_items' => []]]),
        'test.supabase.co/rest/v1/fridges*' => Http::response([['id' => 7, 'name' => 'Kulkas dapur'], ['id' => 8, 'name' => 'Freezer']]),
        'test.supabase.co/rest/v1/food_items*' => Http::response([fridgeRow(['fridge_id' => 8])]),
    ]);

    $this->withSession(supabaseSession())->get('/kulkas?kulkas=8')
        ->assertOk()
        ->assertSee('Semua kulkas')
        ->assertSee('Freezer');

    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/rest/v1/food_items') && $request['fridge_id'] === 'eq.8');
});

it('shows 15 items per page and remembers the opened fridge', function () {
    $rows = array_map(fn (int $i) => fridgeRow(['id' => $i, 'name' => 'Bahan '.$i, 'fridge_id' => 8]), range(1, 16));
    Http::fake([
        'test.supabase.co/rest/v1/household_members*' => Http::response([]),
        'test.supabase.co/rest/v1/households*' => Http::response([['fridge_capacity' => 50, 'food_items' => []]]),
        'test.supabase.co/rest/v1/fridges*' => Http::response([['id' => 8, 'name' => 'Freezer']]),
        'test.supabase.co/rest/v1/food_items*' => Http::response($rows),
    ]);

    $this->withSession(supabaseSession())->get('/kulkas?kulkas=8&page=2')
        ->assertOk()
        ->assertSee('Bahan 16')
        ->assertDontSee('Bahan 15<', false)
        ->assertSee('Hal 2 dari 2')
        ->assertSessionHas('last_fridge_id', 8);
});

it('ignores a fridge id that is not in this household', function () {
    Http::fake([
        'test.supabase.co/rest/v1/household_members*' => Http::response([]),
        'test.supabase.co/rest/v1/households*' => Http::response([['fridge_capacity' => 50, 'food_items' => []]]),
        'test.supabase.co/rest/v1/fridges*' => Http::response([['id' => 7, 'name' => 'Kulkas dapur']]),
        'test.supabase.co/rest/v1/food_items*' => Http::response([]),
    ]);

    $this->withSession(supabaseSession())->get('/kulkas?kulkas=99')->assertOk();

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'fridge_id='));
});

it('lists the household fridge from the Data API as the user', function () {
    fakeMembersAnd([Http::response([fridgeRow()])]);

    $this->withSession(supabaseSession())->get('/kulkas?kategori=susu_telur&q=susu')
        ->assertOk()
        ->assertSee('Susu UHT')
        ->assertSee('Hans Vere Liem')
        ->assertSee('1000 ml');

    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/rest/v1/food_items')
        && $request->hasHeader('Authorization', 'Bearer user-access-token')
        && $request['household_id'] === 'eq.1'
        && $request['status'] === 'eq.tersedia'
        && $request['category'] === 'eq.susu_telur'
        && $request['name'] === 'ilike.*susu*');
});

it('subscribes the fridge list to Realtime with only the publishable key', function () {
    config(['services.supabase.secret_key' => 'sb_secret_test']);
    fakeMembersAnd([Http::response([fridgeRow()])]);

    $this->withSession(supabaseSession())->get('/kulkas')
        ->assertOk()
        ->assertSee('data-realtime-table="food_items"', false)
        ->assertSee('data-household-id="1"', false)
        ->assertSee('sb_publishable_test')
        ->assertDontSee('sb_secret_test')
        ->assertDontSee('user-access-token');
});

it('marks the count, capacity, add button and detail panel for Realtime reloads', function () {
    fakeMembersAnd([Http::response([fridgeRow()]), Http::response([fridgeRow()])]);

    $this->withSession(supabaseSession())->get('/kulkas/3')
        ->assertOk()
        ->assertSeeInOrder([
            'data-realtime-part="subtitle"', '1 bahan tersedia',
            'data-realtime-part="add-button"',
            'data-realtime-part="capacity"', 'Terpakai 1/50 bahan',
            'data-realtime-part="detail"', '1000 ml',
        ], false)
        ->assertDontSee('data-load-failed', false);
});

it('offers fraction buttons only for round amounts and a slider for any amount', function (array $row, array $see, array $dontSee) {
    fakeMembersAnd([Http::response([]), Http::response([fridgeRow($row)])]);

    $response = $this->withSession(supabaseSession())->get('/kulkas/3')->assertOk();

    foreach ($see as $text) {
        $response->assertSee($text, false);
    }
    foreach ($dontSee as $text) {
        $response->assertDontSee($text, false);
    }
})->with([
    'susu 1 l: tombol bulat + slider' => [['quantity' => 1000, 'initial_quantity' => 1000], ['Pakai ¼ (250 ml)', 'Pakai ½ (500 ml)', 'type="range"', 'max="1000"'], []],
    'kaleng 330 ml: ½ bulat, ¼ dan ¾ lewat slider' => [['quantity' => 330, 'initial_quantity' => 330], ['Pakai ½ (165 ml)', 'type="range"', 'max="330"'], ['Pakai ¼', 'Pakai ¾']],
    'telur: tombol 1 butir, slider per butir' => [['quantity' => 6, 'initial_quantity' => 10, 'unit' => 'butir'], ['Pakai 1 butir', 'step="1"'], []],
    'susu 1 buah 500 g: slider sebagian dengan gram' => [['quantity' => 1, 'initial_quantity' => 1, 'unit' => 'buah', 'weight_grams' => 500], ['type="range"', 'step="0.05"', '0,5 buah ≈ 250 g'], ['Pakai 1 buah']],
    'mi 9 bungkus: slider per bungkus' => [['quantity' => 9, 'initial_quantity' => 12, 'unit' => 'bungkus'], ['Pakai 1 bungkus', 'min="1" max="9" step="1" value="5"'], []],
    'roti 1 bungkus: slider sebagian' => [['quantity' => 1, 'initial_quantity' => 2, 'unit' => 'bungkus'], ['step="0.05"', '0,5 bungkus'], ['Pakai 1 bungkus']],
    'sisa 1,5 bungkus: slider tetap bisa sampai habis' => [['quantity' => 1.5, 'initial_quantity' => 2, 'unit' => 'bungkus'], ['max="1.5" step="0.05"'], []],
    'susu 2 kotak: slider sebagian' => [['quantity' => 2, 'initial_quantity' => 2, 'unit' => 'kotak'], ['Pakai 1 kotak', 'step="0.05"'], []],
]);

it('sends the user back to the fridge when the item was already used up', function () {
    Http::fake(['test.supabase.co/rest/v1/rpc/use_food_item' => Http::response([])]);

    $this->withSession(supabaseSession())->post('/kulkas/10/pakai', ['amount' => 0.5])
        ->assertRedirect(route('fridge.index'))
        ->assertSessionHas('status', 'Bahan ini sudah habis atau tidak ada lagi di kulkas.');
});

it('shows an item without an expiry date', function () {
    fakeMembersAnd([Http::response([]), Http::response([fridgeRow(['expires_at' => null])])]);

    $this->withSession(supabaseSession())->get('/kulkas/3')
        ->assertOk()
        ->assertSee('Tanggal kedaluwarsa belum diisi')
        ->assertSee('Tandai dimasak');
});

it('returns 404 for an item outside the household', function () {
    fakeMembersAnd([Http::response([fridgeRow()]), Http::response([])]);

    $this->withSession(supabaseSession())->get('/kulkas/99')->assertNotFound();
});

it('tells the user when the fridge cannot be loaded', function () {
    fakeMembersAnd([Http::response(['message' => 'boom'], 500)]);

    $this->withSession(supabaseSession())->get('/kulkas')
        ->assertOk()
        ->assertSee('Isi kulkas belum bisa dimuat')
        // Realtime mengabaikan halaman ini supaya angka 0 tidak menimpa tampilan yang benar.
        ->assertSee('data-load-failed', false);
});

it('adds a manual item to the household fridge', function () {
    fakeMembersAnd([]);
    Http::fake(['test.supabase.co/rest/v1/rpc/add_food_items' => Http::response([12])]);

    $this->withSession(supabaseSession())->post('/kulkas', [
        'name' => 'Bawang merah', 'category' => 'bumbu', 'quantity' => '1', 'unit' => 'kg',
        'price' => '42000', 'purchased_at' => '2026-11-19', 'expires_at' => '2026-12-03',
    ])->assertRedirect(route('fridge.show', 12));

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/rest/v1/rpc/add_food_items')
        && $request->hasHeader('Authorization', 'Bearer user-access-token')
        && $request['p_household_id'] === 1
        && $request['p_items'][0]['name'] === 'Bawang merah'
        && $request['p_items'][0]['unit'] === 'kg'
        && $request['p_items'][0]['input_source'] === 'manual'
        && ! isset($request['p_items'][0]['added_by']));
});

it('rejects a unit outside the list and an expiry before the purchase date', function () {
    $this->withSession(supabaseSession())->post('/kulkas', [
        'name' => 'Telur', 'category' => 'susu_telur', 'quantity' => '10', 'unit' => 'pcs',
        'purchased_at' => '2026-11-19', 'expires_at' => '2026-11-01',
    ])->assertSessionHasErrors(['unit', 'expires_at']);

    Http::assertNothingSent();
});

it('marks an item as wasted through the Data API', function () {
    fakeMembersAnd([Http::response([['id' => 3]])]);

    $this->withSession(supabaseSession())->patch('/kulkas/3/status', ['status' => 'dibuang'])
        ->assertRedirect(route('fridge.index'));

    Http::assertSent(fn (Request $request) => $request->method() === 'PATCH'
        && str_contains(urldecode($request->url()), 'id=eq.3&household_id=eq.1&status=eq.tersedia')
        && $request->data() === ['status' => 'dibuang']);
});

it('tells the user when another member already cooked or wasted the item', function () {
    fakeMembersAnd([Http::response([])]);

    $this->withSession(supabaseSession())->patch('/kulkas/3/status', ['status' => 'dimasak'])
        ->assertRedirect(route('fridge.index'))
        ->assertSessionHas('status', 'Bahan ini sudah dimasak, dibuang, atau tidak ada lagi di kulkas.');
});

it('only accepts cooked or wasted as a new status', function () {
    $this->withSession(supabaseSession())->patch('/kulkas/3/status', ['status' => 'tersedia'])
        ->assertSessionHasErrors('status');
});

it('shows the remaining weight after part of an item was used', function () {
    $eggs = fridgeRow(['name' => 'Telur', 'quantity' => 3, 'initial_quantity' => 6, 'unit' => 'butir', 'weight_grams' => 360]);
    fakeMembersAnd([Http::response([$eggs]), Http::response([$eggs])]);

    $this->withSession(supabaseSession())->get('/kulkas/3')
        ->assertOk()
        ->assertSee('180 g')
        ->assertDontSee('360 g');
});

it('keeps the original weight in the edit form so saving does not shrink it twice', function () {
    fakeMembersAnd([Http::response([fridgeRow(['quantity' => 3, 'initial_quantity' => 6, 'unit' => 'butir', 'weight_grams' => 360])])]);

    $this->withSession(supabaseSession())->get('/kulkas/3/ubah')
        ->assertOk()
        ->assertSee('Berat awal (g)')
        ->assertSee('value="360"', false);
});

it('counts expired items apart from the ones about to expire on the dashboard', function () {
    $today = now('Asia/Jakarta');
    Http::fake([
        'test.supabase.co/rest/v1/food_items*' => Http::response([
            fridgeRow(['id' => 1, 'expires_at' => $today->copy()->subDays(3)->toDateString()]),
            fridgeRow(['id' => 2, 'expires_at' => $today->copy()->addDay()->toDateString()]),
        ]),
        '*' => Http::response([]),
    ]);

    $this->withSession(supabaseSession())->get('/')
        ->assertOk()
        ->assertViewHas('stats', fn (array $stats) => $stats['segera'] === 1 && $stats['lewat'] === 1);
});

it('gives the member dot the avatar colour of that member', function () {
    fakeMembersAnd([]);
    session(supabaseSession());

    expect(view('partials.member-dot', ['name' => 'Hans Vere Liem'])->render())->toContain('bg-olive-700');
});

it('falls back to an existing fridge when the last opened one is gone', function () {
    Http::fake([
        'test.supabase.co/rest/v1/households*' => Http::response([['fridge_capacity' => 50, 'food_items' => []]]),
        'test.supabase.co/rest/v1/fridges*' => Http::response([['id' => 7, 'name' => 'Kulkas dapur', 'capacity' => 20]]),
        '*' => Http::response([]),
    ]);

    $this->withSession([...supabaseSession(), 'last_fridge_id' => 99])->get('/items/manual')
        ->assertOk()
        ->assertSee('<option value="7" selected', false);
});

it('keeps the chosen tab, category and fridge when searching or picking a category', function () {
    Http::fake([
        'test.supabase.co/rest/v1/fridges*' => Http::response([['id' => 8, 'name' => 'Freezer', 'capacity' => 20]]),
        '*' => Http::response([]),
    ]);

    $this->withSession(supabaseSession())->get('/kulkas?status=dibuang&kategori=sayur&kulkas=8')
        ->assertOk()
        ->assertSee('<input type="hidden" name="status" value="dibuang"><input type="hidden" name="kategori" value="sayur"><input type="hidden" name="kulkas" value="8">', false)
        ->assertSee(route('fridge.index', ['status' => 'dibuang', 'kategori' => 'buah', 'kulkas' => 8]))
        ->assertSee(route('fridge.index', ['status' => 'dibuang', 'kulkas' => 8]));
});

function foodItemForm(array $overrides = []): array
{
    return [
        'name' => 'Telur', 'category' => 'susu_telur', 'quantity' => '10', 'unit' => 'butir',
        'quantity_original' => '10', 'unit_original' => 'butir',
        'purchased_at' => '2026-11-18', 'expires_at' => '2026-12-03',
        ...$overrides,
    ];
}

it('leaves quantity and unit out of the update when only other fields changed', function () {
    fakeMembersAnd([Http::response([['id' => 3]])]);

    $this->withSession(supabaseSession())->put('/kulkas/3', foodItemForm(['name' => 'Telur ayam', 'quantity' => '10.00']))
        ->assertRedirect(route('fridge.show', 3));

    Http::assertSent(fn (Request $request) => $request->method() === 'PATCH'
        && str_contains(urldecode($request->url()), 'id=eq.3&household_id=eq.1&status=eq.tersedia')
        && $request->data() === [
            'name' => 'Telur ayam', 'category' => 'susu_telur', 'purchased_at' => '2026-11-18', 'expires_at' => '2026-12-03',
        ]);
});

it('sends quantity and unit together when one of them changed or the form is from an old tab', function (array $form, array $sent) {
    fakeMembersAnd([Http::response([['id' => 3]])]);

    $this->withSession(supabaseSession())->put('/kulkas/3', $form)->assertRedirect(route('fridge.show', 3));

    Http::assertSent(fn (Request $request) => $request->method() === 'PATCH'
        && array_intersect_key($request->data(), ['quantity' => 0, 'unit' => 0]) === $sent
        && array_diff_key($request->data(), ['quantity_original' => 0, 'unit_original' => 0]) === $request->data());
})->with([
    'jumlah berubah' => [fn () => foodItemForm(['quantity' => '8']), ['quantity' => '8', 'unit' => 'butir']],
    'satuan berubah' => [fn () => foodItemForm(['unit' => 'buah']), ['quantity' => '10', 'unit' => 'buah']],
    'tab lama tanpa field tersembunyi' => [
        fn () => array_diff_key(foodItemForm(), ['quantity_original' => 0, 'unit_original' => 0]),
        ['quantity' => '10', 'unit' => 'butir'],
    ],
]);

it('sends price and weight only when the user changed them', function (array $form, array $sent) {
    fakeMembersAnd([Http::response([['id' => 3]])]);

    $this->withSession(supabaseSession())->put('/kulkas/3', foodItemForm($form))->assertRedirect(route('fridge.show', 3));

    Http::assertSent(fn (Request $request) => $request->method() === 'PATCH'
        && array_diff_key($request->data(), ['name' => 0, 'category' => 0, 'purchased_at' => 0, 'expires_at' => 0]) === $sent);
})->with([
    'tidak berubah' => [['price' => '28000', 'price_original' => '28000', 'weight_grams' => '600', 'weight_grams_original' => '600.00'], []],
    'tetap kosong' => [['price' => '', 'price_original' => '', 'weight_grams' => '', 'weight_grams_original' => ''], []],
    'diubah' => [['price' => '30000', 'price_original' => '28000', 'weight_grams' => '650', 'weight_grams_original' => ''], ['weight_grams' => '650', 'price' => '30000']],
    'harga kosong menjadi 0, berat dikosongkan' => [['price' => '0', 'price_original' => '', 'weight_grams' => '', 'weight_grams_original' => '600'], ['weight_grams' => null, 'price' => '0']],
]);

it('rejects invalid original values from the edit form', function () {
    $this->withSession(supabaseSession())->put('/kulkas/3', foodItemForm(['quantity_original' => 'banyak', 'unit_original' => 'pcs']))
        ->assertSessionHasErrors(['quantity_original', 'unit_original']);

    Http::assertNothingSent();
});

it('keeps the original quantity from when the form was opened after a validation error', function () {
    fakeMembersAnd([Http::response([fridgeRow(['quantity' => 6, 'initial_quantity' => 10, 'unit' => 'butir'])])]);

    $this->withSession(supabaseSession())->from('/kulkas/3/ubah')->followingRedirects()
        ->put('/kulkas/3', foodItemForm(['name' => '']))
        ->assertOk()
        ->assertSee('name="quantity_original" value="10"', false)
        ->assertSee('name="unit_original" value="butir"', false);
});

it('fills the original quantity and unit when the edit form is opened', function () {
    fakeMembersAnd([Http::response([fridgeRow()])]);

    $this->withSession(supabaseSession())->get('/kulkas/3/ubah')
        ->assertOk()
        ->assertSee('name="quantity_original" value="1000"', false)
        ->assertSee('name="unit_original" value="ml"', false);
});

it('does not save changes to an item that was already cooked or wasted', function () {
    fakeMembersAnd([Http::response([])]);

    $this->withSession(supabaseSession())->put('/kulkas/3', foodItemForm())
        ->assertRedirect(route('fridge.index'))
        ->assertSessionHas('status', 'Bahan ini sudah dimasak, dibuang, atau tidak ada lagi di kulkas.');
});

it('does not open the edit form of an item that was already cooked or wasted', function () {
    fakeMembersAnd([Http::response([fridgeRow(['status' => 'dimasak'])])]);

    $this->withSession(supabaseSession())->get('/kulkas/3/ubah')
        ->assertRedirect(route('fridge.index'))
        ->assertSessionHas('status', 'Bahan ini sudah dimasak, dibuang, atau tidak ada lagi di kulkas.');
});

it('marks the expiry date as touched after a rejected form only when the user typed their own', function (?string $purchasedAt, string $expiresAt, bool $touched) {
    $this->travelTo('2026-12-10 09:00:00');
    fakeMembersAnd([]);

    // sayur: umur simpan 5 hari dari tanggal beli.
    $response = $this->withSession(supabaseSession())->from('/items/manual')->followingRedirects()->post('/kulkas', [
        'name' => '', 'category' => 'sayur', 'quantity' => '1', 'unit' => 'ikat',
        'purchased_at' => $purchasedAt, 'expires_at' => $expiresAt,
    ])->assertOk()->assertSee('value="'.$expiresAt.'"', false);

    $touched ? $response->assertSee('data-touched="1"', false) : $response->assertDontSee('data-touched', false);
})->with([
    'terisi otomatis dari tanggal beli lama' => ['2026-12-01', '2026-12-06', false],
    'terisi otomatis tanpa tanggal beli' => [null, '2026-12-15', false],
    'diketik user' => ['2026-12-01', '2026-12-15', true],
]);

it('does not mark the default expiry date as touched on a new manual form', function () {
    fakeMembersAnd([]);

    $this->withSession(supabaseSession())->get('/items/manual')
        ->assertOk()
        ->assertSee('value="'.now('Asia/Jakarta')->addDays(3)->toDateString().'"', false)
        ->assertDontSee('data-touched', false);
});
