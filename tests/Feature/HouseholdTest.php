<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'services.supabase.url' => 'https://test.supabase.co',
        'services.supabase.publishable_key' => 'sb_publishable_test',
    ]);
    Http::preventStrayRequests();
});

it('sends a user without a household to the setup page', function () {
    Http::fake(['test.supabase.co/rest/v1/household_members*' => Http::response([])]);

    $this->withSession(supabaseSession(household: null))->get('/')
        ->assertRedirect(route('household.setup'));
});

it('loads the household of a returning member through the Data API with their token', function () {
    Http::fake([
        'test.supabase.co/rest/v1/household_members*' => Http::response([
            ['role' => 'member', 'households' => ['id' => 7, 'name' => 'Kos Melati']],
        ]),
        'test.supabase.co/rest/v1/food_items*' => Http::response([]),
        'test.supabase.co/rest/v1/activity_logs*' => Http::response([]),
        'test.supabase.co/rest/v1/food_waste*' => Http::response([]),
        'test.supabase.co/rest/v1/consumption*' => Http::response([]),
        'test.supabase.co/rest/v1/meal_plans*' => Http::response([]),
    ]);

    $this->withSession(supabaseSession(household: null))->get('/')
        ->assertOk()
        ->assertSee('Kos Melati')
        ->assertSessionHas('household', ['id' => 7, 'name' => 'Kos Melati', 'invite_code' => null, 'role' => 'member', 'fridge_capacity' => 50]);

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'household_invite_code'));

    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer user-access-token')
        && $request->hasHeader('apikey', 'sb_publishable_test')
        && str_contains(urldecode($request->url()), 'user_id=eq.00000000-0000-4000-8000-00000000000a'));
});

it('creates a household and makes the creator its owner', function () {
    Http::fake([
        'test.supabase.co/rest/v1/households*' => Http::response([['id' => 9, 'name' => 'Kos Mawar']], 201),
        'test.supabase.co/rest/v1/rpc/household_invite_code' => Http::response(json_encode('AB23CD')),
    ]);

    $this->withSession(supabaseSession(household: null))->post('/rumah', ['name' => '  Kos Mawar  '])
        ->assertRedirect(route('dashboard'))
        ->assertSessionHas('household', ['id' => 9, 'name' => 'Kos Mawar', 'invite_code' => 'AB23CD', 'role' => 'owner', 'fridge_capacity' => 50]);

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->data() === ['name' => 'Kos Mawar']
        && $request->hasHeader('Authorization', 'Bearer user-access-token'));
});

it('joins a household with an invite code typed into six boxes', function () {
    Http::fake([
        'test.supabase.co/rest/v1/rpc/join_household' => Http::response(9),
        'test.supabase.co/rest/v1/household_members*' => Http::response([
            ['role' => 'member', 'households' => ['id' => 9, 'name' => 'Kos Mawar']],
        ]),
    ]);

    $this->withSession(supabaseSession(household: null))->post('/rumah/gabung', ['kode' => ['a', 'b', '2', '3', 'c', 'd']])
        ->assertRedirect(route('dashboard'))
        ->assertSessionHas('household', ['id' => 9, 'name' => 'Kos Mawar', 'invite_code' => null, 'role' => 'member', 'fridge_capacity' => 50]);

    Http::assertSent(fn (Request $request) => str_contains(urldecode($request->url()), 'household_id=eq.9'));

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/rpc/join_household')
        && $request->data() === ['p_invite_code' => 'AB23CD']);
});

it('explains an unknown invite code in Indonesian', function () {
    Http::fake(['test.supabase.co/rest/v1/rpc/join_household' => Http::response(['code' => 'P0002', 'message' => 'Kode undangan tidak ditemukan'], 404)]);

    $this->withSession(supabaseSession(household: null))->from('/rumah/mulai')
        ->post('/rumah/gabung', ['kode' => str_split('ZZZZZZ')])
        ->assertRedirect('/rumah/mulai')
        ->assertSessionHasErrors(['invite_code' => 'Kode undangan tidak ditemukan. Cek lagi ke pemilik rumah.'])
        ->assertSessionMissing('household');
});

it('rejects a malformed invite code without calling Supabase', function (array $code) {
    Http::fake();

    $this->withSession(supabaseSession(household: null))->post('/rumah/gabung', ['kode' => $code])
        ->assertSessionHasErrors('invite_code');

    Http::assertNothingSent();
})->with([
    'terlalu pendek' => [['A', 'B', 'C']],
    'huruf O dan angka 0' => [str_split('ABCO0D')],
]);

it('does not let guests create or join a household', function () {
    Http::fake();

    $this->post('/rumah', ['name' => 'Kos Mawar'])->assertRedirect(route('login'));
    $this->post('/rumah/gabung', ['kode' => str_split('AB23CD')])->assertRedirect(route('login'));

    Http::assertNothingSent();
});

it('shows the real household members with their names', function () {
    Http::fake(['test.supabase.co/rest/v1/household_members*' => Http::response([
        ['user_id' => '00000000-0000-4000-8000-00000000000a', 'role' => 'owner', 'joined_at' => '2026-11-12T08:00:00+00:00', 'profiles' => ['full_name' => 'Hans Vere Liem']],
        ['user_id' => '00000000-0000-4000-8000-00000000000b', 'role' => 'member', 'joined_at' => '2026-11-13T02:00:00+00:00', 'profiles' => ['full_name' => 'Rina']],
    ]), 'test.supabase.co/rest/v1/profiles*' => Http::response([['email_reminders' => true]]), 'test.supabase.co/rest/v1/fridges*' => Http::response([])]);

    $this->withSession(supabaseSession(['id' => 1, 'name' => 'Kos Melati', 'invite_code' => 'MLT72K', 'role' => 'owner']))->get('/rumah')
        ->assertOk()
        ->assertSee('Anggota · 2')
        ->assertSee('Hans Vere Liem (kamu)')
        ->assertSee('Rina')
        ->assertSee('Keluarkan');

    Http::assertSent(fn (Request $request) => str_contains(urldecode($request->url()), 'household_id=eq.1')
        && str_contains(urldecode($request->url()), 'profiles(full_name)'));
});

it('lets the owner remove another member through the Data API', function () {
    Http::fake(['test.supabase.co/rest/v1/household_members*' => Http::response([['user_id' => '00000000-0000-4000-8000-00000000000b']])]);

    $this->withSession(supabaseSession())->from('/rumah')
        ->delete('/rumah/anggota/00000000-0000-4000-8000-00000000000b')
        ->assertRedirect('/rumah')
        ->assertSessionHas('status', 'Anggota sudah dikeluarkan dan kode undangan diganti. Bagikan kode yang baru.');

    expect(session('household'))->toHaveKey('invite_code', null);

    Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
        && str_contains(urldecode($request->url()), 'household_id=eq.1')
        && str_contains(urldecode($request->url()), 'user_id=eq.00000000-0000-4000-8000-00000000000b')
        && $request->hasHeader('Authorization', 'Bearer user-access-token'));
});

it('shows an error without claiming invite rotation when removing a member deletes no rows', function () {
    Http::fake(['test.supabase.co/rest/v1/household_members*' => Http::response([])]);

    $this->withSession(supabaseSession())->from('/rumah')
        ->delete('/rumah/anggota/00000000-0000-4000-8000-00000000000b')
        ->assertRedirect('/rumah')
        ->assertSessionHas('household.invite_code', 'MLT72K')
        ->assertSessionHas('status', 'Anggota belum bisa dikeluarkan. Coba lagi sebentar.');
});

it('forbids members and self removal before calling Supabase', function (?array $household, string $userId) {
    Http::fake();

    $this->withSession(supabaseSession($household))->delete("/rumah/anggota/{$userId}")->assertForbidden();

    Http::assertNothingSent();
})->with([
    'member biasa' => [['id' => 1, 'name' => 'Kos Melati', 'invite_code' => 'MLT72K', 'role' => 'member'], '00000000-0000-4000-8000-00000000000b'],
    'owner keluarkan diri sendiri' => [['id' => 1, 'name' => 'Kos Melati', 'invite_code' => 'MLT72K', 'role' => 'owner'], '00000000-0000-4000-8000-00000000000a'],
    'owner keluarkan diri sendiri (huruf besar)' => [['id' => 1, 'name' => 'Kos Melati', 'invite_code' => 'MLT72K', 'role' => 'owner'], '00000000-0000-4000-8000-00000000000A'],
]);

it('shows the invite code only to the owner', function () {
    Http::fake([
        'test.supabase.co/rest/v1/household_members*' => Http::response([]),
        'test.supabase.co/rest/v1/profiles*' => Http::response([['email_reminders' => true]]),
        'test.supabase.co/rest/v1/fridges*' => Http::response([]),
    ]);

    $this->withSession(supabaseSession())->get('/rumah')
        ->assertSee('MLT72K')
        ->assertDontSee('Keluar dari rumah ini');

    $this->withSession(supabaseSession(['id' => 1, 'name' => 'Kos Melati', 'invite_code' => null, 'role' => 'member']))->get('/rumah')
        ->assertDontSee('Bagikan kode')
        ->assertSee('Kode undangan hanya bisa dilihat dan dibagikan oleh pemilik rumah.')
        ->assertSee('Keluar dari rumah ini');
});

it('lets a member leave the household', function () {
    Http::fake(['test.supabase.co/rest/v1/household_members*' => fn (Request $request) => $request->method() === 'DELETE'
        ? Http::response([['user_id' => '00000000-0000-4000-8000-00000000000a']])
        : Http::response([])]);

    $this->withSession(supabaseSession(['id' => 1, 'name' => 'Kos Melati', 'invite_code' => null, 'role' => 'member']))
        ->delete('/rumah/keluar')
        ->assertRedirect(route('household.setup'))
        ->assertSessionMissing('household')
        ->assertSessionHas('supabase')
        ->assertSessionHas('status', 'Kamu sudah keluar dari Kos Melati.');

    Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
        && str_contains(urldecode($request->url()), 'user_id=eq.00000000-0000-4000-8000-00000000000a'));
});

it('moves a member who leaves to another household they belong to', function () {
    Http::fake(['test.supabase.co/rest/v1/household_members*' => fn (Request $request) => $request->method() === 'DELETE'
        ? Http::response([['user_id' => '00000000-0000-4000-8000-00000000000a']])
        : Http::response([['role' => 'member', 'households' => ['id' => 2, 'name' => 'Rumah Ortu', 'fridge_capacity' => 80]]])]);

    $this->withSession(supabaseSession(['id' => 1, 'name' => 'Kos Melati', 'invite_code' => null, 'role' => 'member']))
        ->delete('/rumah/keluar')
        ->assertRedirect(route('dashboard'))
        ->assertSessionHas('household', ['id' => 2, 'name' => 'Rumah Ortu', 'invite_code' => null, 'role' => 'member', 'fridge_capacity' => 80])
        ->assertSessionHas('status', 'Kamu sudah keluar dari Kos Melati. Sekarang di Rumah Ortu.');
});

it('still reports a successful leave when looking up another household fails', function () {
    Http::fake(['test.supabase.co/rest/v1/household_members*' => fn (Request $request) => $request->method() === 'DELETE'
        ? Http::response([['user_id' => '00000000-0000-4000-8000-00000000000a']])
        : Http::response(['message' => 'down'], 500)]);

    $this->withSession(supabaseSession(['id' => 1, 'name' => 'Kos Melati', 'invite_code' => null, 'role' => 'member']))
        ->delete('/rumah/keluar')
        ->assertRedirect(route('household.setup'))
        ->assertSessionMissing('household')
        ->assertSessionHas('status', 'Kamu sudah keluar dari Kos Melati.');
});

it('does not let the owner leave their own household', function () {
    Http::fake();

    $this->withSession(supabaseSession())->delete('/rumah/keluar')->assertForbidden();

    Http::assertNothingSent();
});

it('lets the signed-in user update their display name in profiles and session', function () {
    Http::fake([
        'test.supabase.co/rest/v1/profiles*' => Http::response([['id' => '00000000-0000-4000-8000-00000000000a']]),
        'test.supabase.co/auth/v1/user' => Http::response(['id' => '00000000-0000-4000-8000-00000000000a']),
    ]);

    $this->withSession(supabaseSession())
        ->patch('/rumah/profil', ['name' => '  Hans Liem  '])
        ->assertRedirect(route('household.settings'))
        ->assertSessionHas('supabase.user.name', 'Hans Liem')
        ->assertSessionHas('status', 'Nama profil berhasil diperbarui.');

    Http::assertSent(fn (Request $request) => $request->method() === 'PATCH'
        && str_contains(urldecode($request->url()), '/rest/v1/profiles')
        && $request->data() === ['full_name' => 'Hans Liem']);
});

it('saves the email reminder choice on the user profile', function () {
    Http::fake(['test.supabase.co/rest/v1/profiles*' => Http::response([['id' => '00000000-0000-4000-8000-00000000000a']])]);

    $this->withSession(supabaseSession())->from('/rumah')
        ->patch('/rumah/pengingat', ['email_reminders' => '0'])
        ->assertRedirect('/rumah')
        ->assertSessionHas('status', 'Pengingat email dimatikan.');

    Http::assertSent(fn (Request $request) => $request->method() === 'PATCH'
        && str_contains(urldecode($request->url()), 'id=eq.00000000-0000-4000-8000-00000000000a')
        && $request->data() === ['email_reminders' => false]);
});

it('shows the saved reminder choice on the settings page', function () {
    Http::fake([
        'test.supabase.co/rest/v1/household_members*' => Http::response([]),
        'test.supabase.co/rest/v1/profiles*' => Http::response([['email_reminders' => false]]),
        'test.supabase.co/rest/v1/fridges*' => Http::response([]),
    ]);

    $this->withSession(supabaseSession())->get('/rumah')
        ->assertOk()
        ->assertSee('data-autosubmit', false)
        ->assertDontSee('checked data-autosubmit', false);
});

it('lists every household of the user and switches the active one', function () {
    Http::fake([
        'test.supabase.co/rest/v1/household_members*' => Http::response([['role' => 'member', 'households' => ['id' => 2, 'name' => 'Rumah Ortu', 'fridge_capacity' => 80]]]),
    ]);

    $this->withSession(supabaseSession())->post('/rumah/pilih/2')
        ->assertRedirect(route('dashboard'))
        ->assertSessionHas('household.id', 2)
        ->assertSessionHas('household.role', 'member');

    Http::assertSent(fn (Request $request) => str_contains(urldecode($request->url()), 'household_id=eq.2')
        && str_contains(urldecode($request->url()), 'user_id=eq.00000000-0000-4000-8000-00000000000a'));
});

it('refuses to switch to a household the user is not a member of', function () {
    Http::fake(['test.supabase.co/rest/v1/household_members*' => Http::response([])]);

    $this->withSession(supabaseSession())->post('/rumah/pilih/9')->assertNotFound();
});

it('lets the owner add a fridge and forbids members', function () {
    Http::fake(['test.supabase.co/rest/v1/fridges*' => Http::response([['id' => 7]], 201)]);

    $this->withSession(supabaseSession())->from('/rumah')->post('/rumah/kulkas', ['name' => ' Freezer ', 'capacity' => '30'])
        ->assertRedirect('/rumah')
        ->assertSessionHas('status', 'Kulkas ditambah.');

    Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request->data() === ['household_id' => 1, 'name' => 'Freezer', 'capacity' => 30]);

    $this->withSession(supabaseSession(['id' => 1, 'name' => 'Kos Melati', 'invite_code' => null, 'role' => 'member']))
        ->post('/rumah/kulkas', ['name' => 'Freezer', 'capacity' => '30'])->assertForbidden();
});

it('lets the owner change the capacity of one fridge and forbids members', function () {
    Http::fake(['test.supabase.co/rest/v1/fridges*' => Http::response([['id' => 7]])]);

    $this->withSession(supabaseSession())->from('/rumah')->patch('/rumah/kulkas/7', ['capacity' => '25'])
        ->assertRedirect('/rumah')
        ->assertSessionHas('status', 'Kapasitas kulkas disimpan.');

    Http::assertSent(fn (Request $request) => $request->method() === 'PATCH'
        && str_contains(urldecode($request->url()), 'id=eq.7&household_id=eq.1')
        && $request->data() === ['capacity' => 25]);

    $this->withSession(supabaseSession())->from('/rumah')->patch('/rumah/kulkas/7', ['capacity' => '0'])
        ->assertSessionHasErrorsIn('fridge', ['capacity' => 'Kapasitas minimal 1 bahan.']);

    $this->withSession(supabaseSession(['id' => 1, 'name' => 'Kos Melati', 'invite_code' => null, 'role' => 'member']))
        ->patch('/rumah/kulkas/7', ['capacity' => '25'])->assertForbidden();
});

it('deletes a fridge of the active household', function () {
    Http::fake(['test.supabase.co/rest/v1/fridges*' => Http::response([['id' => 7]])]);

    $this->withSession(supabaseSession())->from('/rumah')->delete('/rumah/kulkas/7')
        ->assertRedirect('/rumah')
        ->assertSessionHas('status', 'Kulkas dihapus. Bahannya tetap ada.');

    Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
        && str_contains(urldecode($request->url()), 'id=eq.7')
        && str_contains(urldecode($request->url()), 'household_id=eq.1'));
});

it('shows a rejected profile name inside the profile dialog, not on the fridge form', function () {
    Http::fake([
        'test.supabase.co/rest/v1/household_members*' => Http::response([]),
        'test.supabase.co/rest/v1/profiles*' => Http::response([['email_reminders' => true]]),
        'test.supabase.co/rest/v1/fridges*' => Http::response([]),
    ]);

    $this->withSession(supabaseSession())->from('/rumah')->followingRedirects()
        ->patch('/rumah/profil', ['name' => ''])
        ->assertOk()
        ->assertSeeInOrder(['id="edit-profile"', 'data-auto-open', 'text-danger', 'Simpan'], false)
        ->assertViewHas('errors', fn ($errors) => $errors->profile->has('name') && $errors->isEmpty());
});

it('shows a rejected fridge capacity under the fridge list, not in the add form', function () {
    Http::fake([
        'test.supabase.co/rest/v1/household_members*' => Http::response([]),
        'test.supabase.co/rest/v1/profiles*' => Http::response([['email_reminders' => true]]),
        'test.supabase.co/rest/v1/fridges*' => Http::response([['id' => 7, 'name' => 'Freezer', 'capacity' => 30]]),
    ]);

    $this->withSession(supabaseSession())->from('/rumah')->followingRedirects()
        ->patch('/rumah/kulkas/7', ['capacity' => '2000'])
        ->assertOk()
        ->assertSeeInOrder(['Kapasitas Freezer', 'Kapasitas maksimal 1.000 bahan.', 'Nama kulkas baru', 'value="50"'], false)
        ->assertDontSee('value="2000"', false);
});

it('reopens the profile dialog with the typed name when Supabase fails', function () {
    Http::fake([
        'test.supabase.co/rest/v1/household_members*' => Http::response([]),
        'test.supabase.co/rest/v1/profiles*' => fn (Request $request) => $request->method() === 'PATCH'
            ? Http::response(['message' => 'down'], 500)
            : Http::response([['email_reminders' => true]]),
        'test.supabase.co/rest/v1/fridges*' => Http::response([]),
    ]);

    $response = $this->withSession(supabaseSession())->from('/rumah')->followingRedirects()
        ->patch('/rumah/profil', ['name' => 'Nama Baru'])
        ->assertOk()
        ->assertSeeInOrder(['data-auto-open', 'value="Nama Baru"', 'Nama profil belum bisa diperbarui. Coba lagi sebentar.'], false);

    // Nama profil tidak ikut mengisi kolom "Nama kulkas".
    expect(substr_count($response->getContent(), 'value="Nama Baru"'))->toBe(1);
});

it('gives the profile avatar the same colour as in the member list', function () {
    Http::fake([
        'test.supabase.co/rest/v1/household_members*' => Http::response([
            ['user_id' => '00000000-0000-4000-8000-00000000000b', 'role' => 'owner', 'joined_at' => '2026-11-12T08:00:00+00:00', 'profiles' => ['full_name' => 'Rina']],
            ['user_id' => '00000000-0000-4000-8000-00000000000a', 'role' => 'member', 'joined_at' => '2026-11-13T02:00:00+00:00', 'profiles' => ['full_name' => 'Hans Vere Liem']],
        ]),
        'test.supabase.co/rest/v1/profiles*' => Http::response([['email_reminders' => true]]),
        'test.supabase.co/rest/v1/fridges*' => Http::response([]),
    ]);

    $this->withSession(supabaseSession())->get('/rumah')
        ->assertOk()
        ->assertSee('size-[52px] place-items-center rounded-full bg-info', false);
});
