<?php

use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'services.supabase.url' => 'https://test.supabase.co',
        'services.supabase.publishable_key' => 'sb_publishable_test',
    ]);
    Http::preventStrayRequests();
    Http::fake([
        'test.supabase.co/auth/v1/token*' => Http::response(['code' => 400, 'error_code' => 'invalid_credentials', 'msg' => 'x'], 400),
        'test.supabase.co/auth/v1/recover' => Http::response([]),
    ]);
});

function failLogins(int $times, string $email = 'hans@contoh.com'): void
{
    foreach (range(1, $times) as $ignored) {
        test()->post('/masuk', ['email' => $email, 'password' => 'salahsalah'])->assertRedirect();
    }
}

it('stops a seventh login attempt for the same email with an Indonesian page', function () {
    failLogins(6);

    $this->post('/masuk', ['email' => ' HANS@contoh.com ', 'password' => 'salahsalah'])
        ->assertTooManyRequests()
        ->assertSee('Terlalu banyak percobaan')
        ->assertSee('Tunggu sekitar 1 menit, lalu coba lagi.');
});

it('does not lock out another email on the same network', function () {
    failLogins(6);

    $this->post('/masuk', ['email' => 'rina@contoh.com', 'password' => 'salahsalah'])->assertRedirect();
});

it('still allows a password reset after too many failed logins', function () {
    failLogins(6);

    $this->post('/lupa-sandi', ['email' => 'hans@contoh.com'])->assertRedirect()->assertSessionHas('status');
});

it('stops one network from trying many different emails', function () {
    foreach (range(1, 60) as $i) {
        failLogins(1, "orang{$i}@contoh.com");
    }

    $this->post('/masuk', ['email' => 'orang61@contoh.com', 'password' => 'salahsalah'])->assertTooManyRequests();
});

it('counts attempts per page and per account once logged in', function () {
    $other = supabaseSession();
    $other['supabase']['user']['id'] = '00000000-0000-4000-8000-00000000000b';

    foreach (range(1, 6) as $ignored) {
        $this->withSession(supabaseSession())->post('/rumah/gabung', []);
        $this->withSession(supabaseSession())->put('/akun/kata-sandi', []);
    }

    $this->withSession(supabaseSession())->put('/akun/kata-sandi', [])->assertTooManyRequests();
    $this->withSession(supabaseSession())->post('/rumah/gabung', [])->assertRedirect();
    $this->withSession($other)->put('/akun/kata-sandi', [])->assertRedirect();
});

it('limits receipt and fridge photo uploads together per account', function () {
    $other = supabaseSession();
    $other['supabase']['user']['id'] = '00000000-0000-4000-8000-00000000000b';

    foreach (range(1, 5) as $ignored) {
        $this->withSession(supabaseSession())->postJson(route('scan.upload'))->assertUnprocessable();
        $this->withSession(supabaseSession())->postJson(route('fridge-scan.upload'))->assertUnprocessable();
    }

    $blocked = $this->withSession(supabaseSession())->postJson(route('scan.upload'))->assertTooManyRequests();
    expect((int) $blocked->headers->get('Retry-After'))->toBeGreaterThan(540)->toBeLessThanOrEqual(600);

    $this->withSession(supabaseSession())->postJson(route('fridge-scan.upload'))->assertTooManyRequests();
    $this->withSession($other)->postJson(route('scan.upload'))->assertUnprocessable();
});
