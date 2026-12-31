<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['services.supabase.url' => 'https://test.supabase.co']);
    Http::preventStrayRequests();
    Carbon::setTestNow('2026-11-19 10:00:00');
});

afterEach(fn () => Carbon::setTestNow());

it('shows this month waste from the database views with the change from last month', function () {
    Http::fake([
        'test.supabase.co/rest/v1/household_members*' => Http::response([]),
        'test.supabase.co/rest/v1/food_items*' => Http::response([]),
        'test.supabase.co/rest/v1/food_waste_monthly*' => Http::response([
            ['month' => '2026-11-01', 'cooked_count' => 6, 'wasted_count' => 2, 'wasted_value' => 15000],
            ['month' => '2026-10-01', 'cooked_count' => 3, 'wasted_count' => 4, 'wasted_value' => 30000],
        ]),
        'test.supabase.co/rest/v1/food_waste_items*' => Http::response([
            ['name' => 'Susu UHT', 'wasted_count' => 1, 'wasted_value' => 9250],
        ]),
    ]);

    $this->withSession(supabaseSession())->get('/food-waste')
        ->assertOk()
        ->assertSeeInOrder(['Rp 15.000', '-50%', 'dibanding Oktober', 'Rp 30.000'])
        ->assertSee('75%')
        ->assertSeeInOrder(['Susu UHT', '1×', 'Rp 9.250']);

    Http::assertSent(fn (Request $request) => str_contains(urldecode($request->url()), 'food_waste_monthly')
        && str_contains(urldecode($request->url()), 'household_id=eq.1')
        && str_contains(urldecode($request->url()), 'month=gte.2026-06-01'));
    Http::assertSent(fn (Request $request) => str_contains(urldecode($request->url()), 'food_waste_items')
        && str_contains(urldecode($request->url()), 'month=eq.2026-11-01'));
});

it('builds the waste summary from item prices and compares with last month', function () {
    Http::fake([
        'test.supabase.co/rest/v1/household_members*' => Http::response([]),
        'test.supabase.co/rest/v1/food_items*' => Http::response([
            ['name' => 'Bayam', 'category' => 'sayur', 'quantity' => 1, 'initial_quantity' => 1, 'price' => 10000, 'status' => 'dibuang', 'status_changed_at' => '2026-11-10T03:00:00+00:00'],
            ['name' => 'Tomat', 'category' => 'sayur', 'quantity' => 1, 'initial_quantity' => 1, 'price' => 20000, 'status' => 'dibuang', 'status_changed_at' => '2026-10-10T03:00:00+00:00'],
        ]),
        'test.supabase.co/rest/v1/food_waste*' => Http::response([]),
        'generativelanguage.googleapis.com/*' => Http::response(['error' => 'bad request'], 400),
    ]);

    // Gemini gagal, jadi ringkasan memakai fallback yang dihitung dari angka yang sama.
    $this->withSession(supabaseSession())->get('/food-waste')
        ->assertOk()
        ->assertSee('Pemborosan turun 50% dibanding bulan lalu. Kerugian terbesar dari Bayam.');
});

it('says most often only when the wasted items have no price', function () {
    Http::fake([
        'test.supabase.co/rest/v1/household_members*' => Http::response([]),
        'test.supabase.co/rest/v1/food_items*' => Http::response([
            ['name' => 'Bayam', 'category' => 'sayur', 'quantity' => 1, 'initial_quantity' => 1, 'price' => null, 'status' => 'dibuang', 'status_changed_at' => '2026-11-10T03:00:00+00:00'],
            ['name' => 'Tomat', 'category' => 'sayur', 'quantity' => 1, 'initial_quantity' => 1, 'price' => null, 'status' => 'dibuang', 'status_changed_at' => '2026-11-11T03:00:00+00:00'],
            ['name' => 'Tomat', 'category' => 'sayur', 'quantity' => 1, 'initial_quantity' => 1, 'price' => null, 'status' => 'dibuang', 'status_changed_at' => '2026-11-12T03:00:00+00:00'],
        ]),
        'test.supabase.co/rest/v1/food_waste*' => Http::response([]),
        'generativelanguage.googleapis.com/*' => Http::response(['error' => 'bad request'], 400),
    ]);

    $this->withSession(supabaseSession())->get('/food-waste')
        ->assertOk()
        ->assertSee('Tomat paling sering terbuang.')
        ->assertDontSee('Kerugian terbesar');
});

it('shows zeros instead of failing when there is no data or Supabase is down', function () {
    Http::fake([
        'test.supabase.co/rest/v1/household_members*' => Http::response([]),
        'test.supabase.co/rest/v1/food_items*' => Http::response([]),
        'test.supabase.co/rest/v1/food_waste*' => Http::response(['message' => 'boom'], 500),
    ]);

    $this->withSession(supabaseSession())->get('/food-waste')
        ->assertOk()
        ->assertSee('Rp 0')
        ->assertSee('Belum ada bahan yang dibuang bulan ini.');
});

function fakeOneWastedItem(mixed $gemini): void
{
    Http::fake([
        'test.supabase.co/rest/v1/food_items*' => fn (Request $request) => Http::response(
            str_contains(urldecode($request->url()), 'in.(dimasak,dibuang)')
                ? [['name' => 'Bayam', 'category' => 'sayur', 'quantity' => 1, 'initial_quantity' => 1, 'price' => 10000, 'status' => 'dibuang', 'status_changed_at' => '2026-11-10T03:00:00+00:00']]
                : []
        ),
        'test.supabase.co/*' => Http::response([]),
        'generativelanguage.googleapis.com/*' => $gemini,
    ]);
}

function geminiCalls(): int
{
    return Http::recorded(fn (Request $request) => str_contains($request->url(), 'generativelanguage'))->count();
}

it('opens Home without waiting for the AI summary and shows it on the next visit', function () {
    fakeOneWastedItem(Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode(['ringkasan' => 'Ringkasan buatan AI.', 'saran' => ['Beli secukupnya.']])]]]]]]));

    // Ringkasan AI dibuat setelah halaman terkirim, jadi kunjungan pertama memakai teks hitungan sendiri.
    $this->withSession(supabaseSession())->get('/')
        ->assertOk()
        ->assertSee('Kerugian terbesar dari Bayam.')
        ->assertDontSee('Ringkasan buatan AI.');

    $this->withSession(supabaseSession())->get('/')->assertOk()->assertSee('Ringkasan buatan AI.');
    expect(geminiCalls())->toBe(1);
    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'generativelanguage')
        && str_contains($request['contents'][0]['parts'][0]['text'], '"kerugian_terbesar":[{"nama":"Bayam","kali":1,"rupiah":10000}]'));
});

it('does not ask the AI again right after it failed', function () {
    fakeOneWastedItem(Http::response(['error' => 'bad request'], 400));

    $this->withSession(supabaseSession())->get('/food-waste')->assertOk()->assertSee('Kerugian terbesar dari Bayam.');
    $this->withSession(supabaseSession())->get('/food-waste')->assertOk();
    expect(geminiCalls())->toBe(1);

    Carbon::setTestNow(now()->addMinutes(11));
    $this->withSession(supabaseSession())->get('/food-waste')->assertOk();
    expect(geminiCalls())->toBe(2);
});
