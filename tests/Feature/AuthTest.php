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

function supabaseAuthSession(string $accessToken = 'new-access-token'): array
{
    return [
        'access_token' => $accessToken,
        'refresh_token' => 'new-refresh-token',
        'expires_in' => 3600,
        'expires_at' => time() + 3600,
        'user' => ['id' => '00000000-0000-4000-8000-00000000000a', 'email' => 'hans@contoh.com', 'user_metadata' => ['full_name' => 'Hans Vere Liem']],
    ];
}

it('logs in with Supabase and stores the session on the server', function () {
    Http::fake(['test.supabase.co/auth/v1/token*' => Http::response(supabaseAuthSession())]);

    $this->post('/masuk', ['email' => 'hans@contoh.com', 'password' => 'rahasia123'])
        ->assertRedirect(route('dashboard'))
        ->assertSessionHas('supabase.access_token', 'new-access-token')
        ->assertSessionHas('supabase.user.name', 'Hans Vere Liem');

    Http::assertSent(fn (Request $request) => $request->url() === 'https://test.supabase.co/auth/v1/token?grant_type=password'
        && $request->hasHeader('apikey', 'sb_publishable_test')
        && $request['email'] === 'hans@contoh.com');
});

it('shows an Indonesian message for a rejected login', function (string $errorCode, string $message) {
    Http::fake(['test.supabase.co/auth/v1/token*' => Http::response(['code' => 400, 'error_code' => $errorCode, 'msg' => 'x'], 400)]);

    $this->from('/masuk')->post('/masuk', ['email' => 'hans@contoh.com', 'password' => 'salah123'])
        ->assertRedirect('/masuk')
        ->assertSessionHasErrors(['email' => $message])
        ->assertSessionMissing('supabase');
})->with([
    ['invalid_credentials', 'Email atau kata sandi salah.'],
    ['email_not_confirmed', 'Email belum dikonfirmasi. Buka link di email kamu dulu.'],
]);

it('asks the user to confirm their email when Supabase returns no session', function () {
    Http::fake(['test.supabase.co/auth/v1/signup' => Http::response(['id' => 'u1', 'email' => 'baru@contoh.com'])]);

    $this->post('/daftar', ['name' => 'Budi', 'email' => 'baru@contoh.com', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123'])
        ->assertRedirect(route('login'))
        ->assertSessionHas('status')
        ->assertSessionMissing('supabase');

    Http::assertSent(fn (Request $request) => $request['data'] === ['full_name' => 'Budi']);
});

it('logs a new user in right away when email confirmation is off', function () {
    Http::fake(['test.supabase.co/auth/v1/signup' => Http::response(supabaseAuthSession())]);

    $this->post('/daftar', ['name' => 'Hans Vere Liem', 'email' => 'hans@contoh.com', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123'])
        ->assertRedirect(route('household.setup'))
        ->assertSessionHas('supabase.access_token');
});

it('validates the registration form before calling Supabase', function (array $input, string $field) {
    Http::fake();

    $this->post('/daftar', [...['name' => 'Budi', 'email' => 'budi@contoh.com', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123'], ...$input])
        ->assertSessionHasErrors($field);

    Http::assertNothingSent();
})->with([
    'kata sandi pendek' => [['password' => 'pendek', 'password_confirmation' => 'pendek'], 'password'],
    'ulangi beda' => [['password_confirmation' => 'beda12345'], 'password'],
    'email salah' => [['email' => 'bukan-email'], 'email'],
    'nama kosong' => [['name' => ''], 'name'],
]);

it('sends guests to the login page', function () {
    $this->get('/kulkas')->assertRedirect(route('login'));
    $this->get('/rumah/mulai')->assertRedirect(route('login'));
});

it('keeps logged in users away from the login page', function () {
    $this->withSession(supabaseSession())->get('/masuk')->assertRedirect(route('dashboard'));
});

it('refreshes an access token that is about to expire', function () {
    Http::fake([
        'test.supabase.co/auth/v1/token*' => Http::response(supabaseAuthSession('refreshed-token')),
        'test.supabase.co/rest/v1/household_members*' => Http::response([]),
        'test.supabase.co/rest/v1/food_items*' => Http::response([]),
        'test.supabase.co/rest/v1/activity_logs*' => Http::response([]),
        'test.supabase.co/rest/v1/food_waste*' => Http::response([]),
        'test.supabase.co/rest/v1/consumption*' => Http::response([]),
        'test.supabase.co/rest/v1/meal_plans*' => Http::response([]),
    ]);
    $session = supabaseSession();
    $session['supabase']['expires_at'] = time() + 10;

    $this->withSession($session)->get('/')
        ->assertOk()
        ->assertSessionHas('supabase.access_token', 'refreshed-token');

    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'grant_type=refresh_token')
        && $request['refresh_token'] === 'user-refresh-token');
});

it('logs out when the refresh token is no longer valid', function () {
    Http::fake(['test.supabase.co/auth/v1/token*' => Http::response(['error_code' => 'refresh_token_not_found'], 400)]);
    $session = supabaseSession();
    $session['supabase']['expires_at'] = time() - 5;

    $this->withSession($session)->get('/')
        ->assertRedirect(route('login'))
        ->assertSessionMissing('supabase');
});

it('signs out of Supabase on this device only and clears the session', function () {
    Http::fake(['test.supabase.co/auth/v1/logout?scope=local' => Http::response(null, 204)]);

    $this->withSession(supabaseSession())->post('/keluar')
        ->assertRedirect(route('login'))
        ->assertSessionMissing('supabase')
        ->assertSessionMissing('household');

    Http::assertSent(fn (Request $request) => $request->url() === 'https://test.supabase.co/auth/v1/logout?scope=local'
        && $request->hasHeader('Authorization', 'Bearer user-access-token'));
});

it('brings a new user from an invite link back to it with the code filled in', function () {
    Http::fake([
        'test.supabase.co/auth/v1/signup' => Http::response(supabaseAuthSession()),
        'test.supabase.co/rest/v1/rpc/touch_last_seen' => Http::response(null, 204),
    ]);

    $this->get('/rumah/mulai?kode=AB23CD')->assertRedirect(route('login'));
    $this->get('/masuk')->assertSee('Kamu diundang ke sebuah rumah.');

    $this->post('/daftar', ['name' => 'Rina', 'email' => 'rina@contoh.com', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123'])
        ->assertRedirect(route('household.setup', ['kode' => 'AB23CD']));

    $this->get('/rumah/mulai?kode=AB23CD')
        ->assertOk()
        ->assertSee('value="A"', false)
        ->assertSee('value="D"', false);
});

it('ignores an invite code with the wrong format in the link', function () {
    $this->withSession(supabaseSession(household: null))->get('/rumah/mulai?kode=<script>')
        ->assertOk()
        ->assertDontSee('<script>', false);
});

it('sends a password reset email without revealing whether the account exists', function () {
    Http::fake(['test.supabase.co/auth/v1/recover' => Http::response([])]);

    $this->from('/lupa-sandi')->post('/lupa-sandi', ['email' => 'siapa@contoh.com'])
        ->assertRedirect('/lupa-sandi')
        ->assertSessionHas('status', 'Jika email terdaftar, link reset sudah dikirim. Cek juga folder Spam.');

    Http::assertSent(fn (Request $request) => $request->url() === 'https://test.supabase.co/auth/v1/recover'
        && $request['email'] === 'siapa@contoh.com');
});

it('opens the reset form from the email link without using up the token', function () {
    Http::fake();

    $this->get('/atur-ulang-sandi?token_hash=abc123')
        ->assertOk()
        ->assertSee('name="token_hash" value="abc123"', false);

    Http::assertNothingSent();
});

it('sets the new password with the recovery token and signs every session out', function () {
    Http::fake([
        'test.supabase.co/auth/v1/verify' => Http::response(supabaseAuthSession('recovery-token')),
        'test.supabase.co/auth/v1/user' => Http::response(['id' => 'u1']),
        'test.supabase.co/auth/v1/logout?scope=global' => Http::response(null, 204),
    ]);

    $this->post('/atur-ulang-sandi', ['token_hash' => 'abc123', 'password' => 'barubaru1', 'password_confirmation' => 'barubaru1'])
        ->assertRedirect(route('login'))
        ->assertSessionHas('status', 'Kata sandi diganti. Silakan masuk.')
        ->assertSessionMissing('supabase');

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/auth/v1/verify')
        && $request['type'] === 'recovery' && $request['token_hash'] === 'abc123');
    Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
        && $request->hasHeader('Authorization', 'Bearer recovery-token')
        && $request['password'] === 'barubaru1');
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/auth/v1/logout?scope=global'));
});

it('lets a logged in user open the forgot password page', function () {
    $this->withSession(supabaseSession())->get('/lupa-sandi')->assertOk();
});

it('changes the password after checking the old one', function () {
    Http::fake([
        'test.supabase.co/auth/v1/token*' => Http::response(supabaseAuthSession('fresh-token')),
        'test.supabase.co/auth/v1/user' => Http::response(['id' => 'u1']),
    ]);

    $this->withSession(supabaseSession())
        ->put('/akun/kata-sandi', ['current_password' => 'lamalama1', 'password' => 'barubaru1', 'password_confirmation' => 'barubaru1'])
        ->assertRedirect(route('household.settings'))
        ->assertSessionHas('status', 'Kata sandi diganti.')
        ->assertSessionHas('supabase.access_token', 'fresh-token');

    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'grant_type=password')
        && $request['email'] === 'hans@contoh.com' && $request['password'] === 'lamalama1');
    Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
        && $request->hasHeader('Authorization', 'Bearer fresh-token')
        && $request['password'] === 'barubaru1');
});

it('rejects a wrong old password without changing anything', function () {
    Http::fake(['test.supabase.co/auth/v1/token*' => Http::response(['code' => 400, 'error_code' => 'invalid_credentials', 'msg' => 'x'], 400)]);

    $this->withSession(supabaseSession())->from('/akun/kata-sandi')
        ->put('/akun/kata-sandi', ['current_password' => 'salahsalah', 'password' => 'barubaru1', 'password_confirmation' => 'barubaru1'])
        ->assertRedirect('/akun/kata-sandi')
        ->assertSessionHasErrors(['current_password' => 'Kata sandi lama salah.']);

    Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/auth/v1/user'));
});

it('asks for a new link when the reset token is expired or already used', function () {
    Http::fake(['test.supabase.co/auth/v1/verify' => Http::response(['code' => 403, 'error_code' => 'otp_expired', 'msg' => 'x'], 403)]);

    $this->post('/atur-ulang-sandi', ['token_hash' => 'lama', 'password' => 'barubaru1', 'password_confirmation' => 'barubaru1'])
        ->assertRedirect(route('password.request'))
        ->assertSessionHasErrors(['email' => 'Link sudah kedaluwarsa atau terpakai. Minta link baru.']);

    Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/auth/v1/user'));
});

it('keeps the reset link usable when Supabase rejects the new password', function () {
    Http::fake([
        'test.supabase.co/auth/v1/verify' => Http::sequence()
            ->push(supabaseAuthSession('recovery-token'))
            ->push(['code' => 403, 'error_code' => 'otp_expired', 'msg' => 'x'], 403),
        'test.supabase.co/auth/v1/user' => Http::sequence()
            ->push(['code' => 422, 'error_code' => 'same_password', 'msg' => 'x'], 422)
            ->push(['id' => 'u1']),
        'test.supabase.co/auth/v1/logout*' => Http::response(null, 204),
    ]);
    $reset = fn (string $password) => $this->from('/atur-ulang-sandi?token_hash=abc123')
        ->post('/atur-ulang-sandi', ['token_hash' => 'abc123', 'password' => $password, 'password_confirmation' => $password]);

    $reset('lamalama1')
        ->assertRedirect('/atur-ulang-sandi?token_hash=abc123')
        ->assertSessionHasErrors(['password' => 'Kata sandi baru harus berbeda dari kata sandi lama.']);

    $reset('barubaru1')
        ->assertRedirect(route('login'))
        ->assertSessionHas('status', 'Kata sandi diganti. Silakan masuk.')
        ->assertSessionMissing('password_recovery');
});

it('does not reuse a saved recovery token for a different reset link', function () {
    Http::fake(['test.supabase.co/auth/v1/verify' => Http::response(['code' => 403, 'error_code' => 'otp_expired', 'msg' => 'x'], 403)]);

    $this->withSession(['password_recovery' => ['link' => hash('sha256', 'abc123'), 'access_token' => 'recovery-token', 'expires_at' => time() + 3600]])
        ->post('/atur-ulang-sandi', ['token_hash' => 'lain', 'password' => 'barubaru1', 'password_confirmation' => 'barubaru1'])
        ->assertRedirect(route('password.request'));

    Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/auth/v1/user'));
});

it('uses Indonesian messages for rules without their own message', function () {
    Http::fake();

    $this->post('/masuk', ['email' => str_repeat('a', 250).'@contoh.com', 'password' => str_repeat('x', 73)])
        ->assertSessionHasErrors(['email' => 'Email maksimal 255 karakter.', 'password' => 'Kata sandi maksimal 72 karakter.']);

    Http::assertNothingSent();
});
