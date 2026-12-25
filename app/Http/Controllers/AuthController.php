<?php

namespace App\Http\Controllers;

use App\Exceptions\SupabaseException;
use App\Http\Requests\ChangePasswordRequest;
use App\Http\Requests\ForgotPasswordRequest;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Http\Requests\ResetPasswordRequest;
use App\Services\SupabaseService;
use App\Support\SupabaseSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Masuk, daftar, atur ulang kata sandi dan keluar memakai Supabase Auth (email + kata sandi).
 */
class AuthController extends Controller
{
    private const RECOVERY_KEY = 'password_recovery';

    public function __construct(private SupabaseService $supabase) {}

    public function showLogin(): View
    {
        return view('auth.login');
    }

    public function login(LoginRequest $request): RedirectResponse
    {
        try {
            $session = $this->supabase->signInWithPassword($request->validated('email'), $request->validated('password'));
            SupabaseSession::store($session);
        } catch (SupabaseException $e) {
            return back()->withInput($request->only('email'))->withErrors(['email' => $this->message($e)]);
        }

        $request->session()->regenerate();

        return redirect()->intended(route('dashboard'));
    }

    public function showRegister(): View
    {
        return view('auth.register');
    }

    public function register(RegisterRequest $request): RedirectResponse
    {
        try {
            $result = $this->supabase->signUp($request->validated('email'), $request->validated('password'), $request->validated('name'));
        } catch (SupabaseException $e) {
            return back()->withInput($request->only('name', 'email'))->withErrors(['email' => $this->message($e)]);
        }

        // Konfirmasi email aktif: Supabase belum memberi session sampai link di email dibuka.
        if (! isset($result['access_token'])) {
            return redirect()->route('login')->with('status', 'Akun dibuat. Buka link konfirmasi yang dikirim ke '.$request->validated('email').', lalu masuk.');
        }

        try {
            SupabaseSession::store($result);
        } catch (SupabaseException $e) {
            return back()->withInput($request->only('name', 'email'))->withErrors(['email' => $this->message($e)]);
        }

        $request->session()->regenerate();

        // Kembali ke link undangan yang tadi dibuka (mis. /rumah/mulai?kode=ARFRG7) bila ada.
        return redirect()->intended(route('household.setup'));
    }

    public function showForgotPassword(): View
    {
        return view('auth.forgot-password');
    }

    public function sendResetLink(ForgotPasswordRequest $request): RedirectResponse
    {
        try {
            $this->supabase->sendPasswordRecovery($request->validated('email'));
        } catch (SupabaseException $e) {
            return back()->withInput()->withErrors(['email' => $this->message($e)]);
        }

        return back()->withInput()->with('status', 'Jika email terdaftar, link reset sudah dikirim. Cek juga folder Spam.');
    }

    /**
     * Link dari email hanya membuka form. Token sekali pakai baru ditukar saat form dikirim,
     * supaya pemindai link di aplikasi email tidak menghabiskannya duluan.
     */
    public function showResetPassword(Request $request): View|RedirectResponse
    {
        $tokenHash = $request->query('token_hash');

        if (! is_string($tokenHash) || $tokenHash === '') {
            return redirect()->route('password.request')->withErrors(['email' => 'Link tidak valid. Minta link baru.']);
        }

        return view('auth.reset-password', ['tokenHash' => $tokenHash]);
    }

    public function resetPassword(ResetPasswordRequest $request): RedirectResponse
    {
        try {
            $accessToken = $this->recoveryToken($request->validated('token_hash'));
        } catch (SupabaseException $e) {
            $message = $e->errorCode === 'connection_failed'
                ? $this->message($e)
                : 'Link sudah kedaluwarsa atau terpakai. Minta link baru.';

            return redirect()->route('password.request')->withErrors(['email' => $message]);
        }

        try {
            $this->supabase->updatePassword($accessToken, $request->validated('password'));
        } catch (SupabaseException $e) {
            return back()->withErrors(['password' => $this->message($e)]);
        }

        try {
            // Keluarkan semua sesi lama: siapa pun yang tadi memakai kata sandi lama ikut keluar.
            $this->supabase->signOut($accessToken, everywhere: true);
        } catch (SupabaseException) {
            // Kata sandi sudah berganti; gagal logout sesi lama tidak menggagalkan reset.
        }

        // Kalau reset dibuka dari browser yang masih masuk, sesi lokal itu ikut dihapus.
        SupabaseSession::clear();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('status', 'Kata sandi diganti. Silakan masuk.');
    }

    /**
     * Link email hanya bisa ditukar sekali. Hasilnya disimpan di session server, supaya kata sandi yang
     * ditolak (mis. sama dengan yang lama) bisa diganti dan dikirim ulang tanpa meminta link baru.
     */
    private function recoveryToken(string $tokenHash): string
    {
        $saved = session(self::RECOVERY_KEY);

        if (is_array($saved) && $saved['link'] === hash('sha256', $tokenHash) && $saved['expires_at'] > time()) {
            return $saved['access_token'];
        }

        $session = $this->supabase->verifyRecovery($tokenHash);
        $accessToken = (string) ($session['access_token'] ?? '');

        session()->put(self::RECOVERY_KEY, [
            'link' => hash('sha256', $tokenHash),
            'access_token' => $accessToken,
            'expires_at' => time() + (int) ($session['expires_in'] ?? 0),
        ]);

        return $accessToken;
    }

    public function editPassword(): View
    {
        return view('auth.change-password');
    }

    /**
     * Kata sandi lama dicek dengan login ulang; sesi baru itu dipakai untuk mengganti kata sandi,
     * jadi tidak kena aturan "login baru-baru ini" dari Supabase.
     */
    public function changePassword(ChangePasswordRequest $request): RedirectResponse
    {
        try {
            $session = $this->supabase->signInWithPassword((string) SupabaseSession::user()['email'], $request->validated('current_password'));
        } catch (SupabaseException $e) {
            $message = $e->errorCode === 'invalid_credentials' ? 'Kata sandi lama salah.' : $this->message($e);

            return back()->withErrors(['current_password' => $message]);
        }

        try {
            $this->supabase->updatePassword((string) $session['access_token'], $request->validated('password'));
            SupabaseSession::store($session);
        } catch (SupabaseException $e) {
            return back()->withErrors(['password' => $this->message($e)]);
        }

        $request->session()->regenerate();

        return redirect()->route('household.settings')->with('status', 'Kata sandi diganti.');
    }

    /**
     * Access token untuk Supabase Realtime di browser. Middleware supabase.auth sudah memperbaruinya
     * bila hampir habis. Refresh token dan secret key tidak pernah dikirim ke browser.
     */
    public function token(): JsonResponse
    {
        return response()->json([
            'access_token' => SupabaseSession::accessToken(),
            'expires_at' => SupabaseSession::expiresAt(),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function logout(Request $request): RedirectResponse
    {
        $accessToken = SupabaseSession::accessToken();

        if ($accessToken !== null) {
            try {
                $this->supabase->signOut($accessToken);
            } catch (SupabaseException) {
                // Session di Supabase mungkin sudah tidak ada; session lokal tetap dihapus.
            }
        }

        SupabaseSession::clear();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('status', 'Kamu sudah keluar.');
    }

    private function message(SupabaseException $e): string
    {
        return match ($e->errorCode) {
            'invalid_credentials' => 'Email atau kata sandi salah.',
            'email_not_confirmed' => 'Email belum dikonfirmasi. Buka link di email kamu dulu.',
            'user_already_exists', 'email_exists' => 'Email ini sudah terdaftar. Silakan masuk.',
            'weak_password' => 'Kata sandi terlalu lemah. Pakai kombinasi huruf dan angka yang lebih panjang.',
            'same_password' => 'Kata sandi baru harus berbeda dari kata sandi lama.',
            'email_address_invalid' => 'Alamat email ini tidak bisa dipakai. Gunakan email lain.',
            'email_address_not_authorized' => 'Email konfirmasi belum bisa dikirim ke alamat ini. Hubungi pengelola aplikasi.',
            'over_email_send_rate_limit', 'over_request_rate_limit' => 'Terlalu banyak percobaan. Tunggu sebentar lalu coba lagi.',
            'signup_disabled', 'email_provider_disabled' => 'Pendaftaran akun sedang ditutup.',
            'user_banned' => 'Akun ini sedang diblokir.',
            default => 'Tidak bisa terhubung ke server. Coba lagi sebentar.',
        };
    }
}
