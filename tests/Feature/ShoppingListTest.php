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

function fakeShoppingList(array $responses): void
{
    Http::fake([
        'test.supabase.co/rest/v1/household_members*' => Http::response([
            ['user_id' => '00000000-0000-4000-8000-00000000000a', 'role' => 'owner', 'joined_at' => '2026-11-12T08:00:00+00:00', 'profiles' => ['full_name' => 'Hans Vere Liem']],
        ]),
        'test.supabase.co/rest/v1/shopping_list_items*' => Http::sequence($responses),
    ]);
}

it('sends guests to the sign-in page', function () {
    $this->get('/belanja')->assertRedirect(route('login'));
    $this->post('/belanja', ['name' => 'Telur', 'quantity' => '10', 'unit' => 'butir'])->assertRedirect(route('login'));

    Http::assertNothingSent();
});

it('lists the household shopping list with checked items last', function () {
    fakeShoppingList([Http::response([
        ['id' => 4, 'name' => 'Bawang merah', 'quantity' => 1.5, 'unit' => 'kg', 'is_checked' => false, 'created_at' => '2026-11-19T08:00:00+00:00'],
        ['id' => 5, 'name' => 'Telur', 'quantity' => 10, 'unit' => 'butir', 'is_checked' => true, 'created_at' => '2026-11-19T07:00:00+00:00'],
    ])]);

    $this->withSession(supabaseSession())->get('/belanja')
        ->assertOk()
        ->assertSeeInOrder(['Perlu dibeli', 'Bawang merah', '1,5 kg', 'Sudah dibeli', 'Telur', '10 butir'])
        ->assertSeeInOrder(['data-shopping-badge', '>1</span>'], false);

    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/rest/v1/shopping_list_items')
        && $request->hasHeader('Authorization', 'Bearer user-access-token')
        && $request['household_id'] === 'eq.1');
});

it('shows an empty state and a load error', function () {
    fakeShoppingList([Http::response([]), Http::response(['message' => 'boom'], 500)]);

    // Angka 0 tetap ada di HTML (tersembunyi) supaya Realtime bisa memunculkannya.
    $this->withSession(supabaseSession())->get('/belanja')->assertOk()->assertSee('Daftar belanja masih kosong')
        ->assertSeeInOrder(['data-shopping-badge', 'hidden', '>0</span>'], false);
    $this->withSession(supabaseSession())->get('/belanja')->assertOk()->assertSee('Daftar belanja belum bisa dimuat');
});

it('adds an item to the household shopping list', function () {
    fakeShoppingList([]);
    Http::fake(['test.supabase.co/rest/v1/rpc/add_shopping_item' => Http::response(7)]);

    $this->withSession(supabaseSession())->post('/belanja', ['name' => 'Telur', 'quantity' => '10', 'unit' => 'butir'])
        ->assertRedirect(route('shopping.index'))
        ->assertSessionHas('status', 'Telur masuk ke daftar belanja.');

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && str_ends_with($request->url(), '/rest/v1/rpc/add_shopping_item')
        && $request->hasHeader('Authorization', 'Bearer user-access-token')
        && $request->data() === ['p_household_id' => 1, 'p_name' => 'Telur', 'p_quantity' => 10.0, 'p_unit' => 'butir']);
});

it('rejects an empty name, a zero quantity and a unit outside the list', function () {
    $this->withSession(supabaseSession())->post('/belanja', ['name' => '', 'quantity' => '0', 'unit' => 'pcs'])
        ->assertSessionHasErrors(['name', 'quantity', 'unit']);

    $this->withSession(supabaseSession())->patch('/belanja/4', ['is_checked' => 'ya'])
        ->assertSessionHasErrors('is_checked');

    Http::assertNothingSent();
});

it('checks an item as the signed-in user', function () {
    fakeShoppingList([Http::response([['id' => 4]])]);

    $this->withSession(supabaseSession())->patch('/belanja/4', ['is_checked' => '1'])
        ->assertRedirect(route('shopping.index'));

    Http::assertSent(fn (Request $request) => $request->method() === 'PATCH'
        && str_contains(urldecode($request->url()), 'id=eq.4&household_id=eq.1')
        && $request['is_checked'] === true
        && $request['checked_by'] === '00000000-0000-4000-8000-00000000000a');
});

it('removes an item from the household shopping list', function () {
    fakeShoppingList([Http::response([['id' => 4]])]);

    $this->withSession(supabaseSession())->delete('/belanja/4')
        ->assertRedirect(route('shopping.index'));

    Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
        && str_contains(urldecode($request->url()), 'id=eq.4&household_id=eq.1'));
});

it('clears all unchecked or checked items in one Data API request', function () {
    fakeShoppingList([
        Http::response([['id' => 1], ['id' => 2], ['id' => 3]]),
        Http::response([['id' => 4]]),
    ]);

    $this->withSession(supabaseSession())->delete('/belanja', ['group' => 'unchecked'])
        ->assertRedirect(route('shopping.index'))
        ->assertSessionHas('status', '3 item yang perlu dibeli dihapus dari daftar.');

    $this->withSession(supabaseSession())->delete('/belanja', ['group' => 'checked'])
        ->assertRedirect(route('shopping.index'))
        ->assertSessionHas('status', '1 item yang sudah dibeli dihapus dari daftar.');

    Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
        && str_contains(urldecode($request->url()), 'household_id=eq.1&is_checked=eq.false'));
    Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
        && str_contains(urldecode($request->url()), 'household_id=eq.1&is_checked=eq.true'));
});

it('returns 404 when RLS lets no row change', function () {
    fakeShoppingList([Http::response([]), Http::response([])]);

    $this->withSession(supabaseSession())->patch('/belanja/99', ['is_checked' => '1'])->assertNotFound();
    $this->withSession(supabaseSession())->delete('/belanja/99')->assertNotFound();
});

it('returns only the list partial for Realtime reloads', function () {
    fakeShoppingList([Http::response([
        ['id' => 4, 'name' => 'Bawang merah', 'quantity' => 1.5, 'unit' => 'kg', 'is_checked' => false, 'created_at' => '2026-11-19T08:00:00+00:00'],
    ])]);

    $this->withSession(supabaseSession())->get(route('shopping.list'))
        ->assertOk()
        ->assertSee('Bawang merah')
        ->assertSee('data-item-id="4"', false)
        ->assertDontSee('<html', false)
        ->assertHeader('Cache-Control', 'no-store, private');
});

it('answers 503 when the list partial cannot be loaded', function () {
    fakeShoppingList([Http::response(['message' => 'boom'], 500)]);

    $this->withSession(supabaseSession())->get(route('shopping.list'))->assertStatus(503);
});

it('gives the browser only safe Realtime settings', function () {
    config(['services.supabase.secret_key' => 'sb_secret_should_never_reach_the_browser']);
    fakeShoppingList([Http::response([])]);

    $this->withSession(supabaseSession())->get('/belanja')
        ->assertOk()
        ->assertSee('data-supabase-url="https://test.supabase.co"', false)
        ->assertSee('data-supabase-key="sb_publishable_test"', false)
        ->assertSee('data-household-id="1"', false)
        ->assertDontSee('user-access-token')
        ->assertDontSee('sb_secret_should_never_reach_the_browser')
        ->assertDontSee('user-refresh-token');
});
