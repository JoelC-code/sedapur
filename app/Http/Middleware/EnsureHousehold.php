<?php

namespace App\Http\Middleware;

use App\Exceptions\SupabaseException;
use App\Services\HouseholdService;
use App\Support\SupabaseSession;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Halaman aplikasi butuh rumah aktif. User yang belum punya rumah diarahkan ke /rumah/mulai;
 * yang dikeluarkan dari rumah aktifnya dipindah ke rumah lain miliknya, bila ada.
 * Dipasang setelah EnsureSupabaseSession.
 */
class EnsureHousehold
{
    public function __construct(private HouseholdService $households) {}

    public function handle(Request $request, Closure $next): Response
    {
        $household = SupabaseSession::household();
        $user = SupabaseSession::user();

        $token = (string) SupabaseSession::accessToken();
        $userId = (string) ($user['id'] ?? '');
        $activeId = $household['id'] ?? null;

        try {
            $cached = $this->households->firstFor($token, $userId, $activeId);
        } catch (SupabaseException $e) {
            if ($household === null) {
                throw $e;
            }

            $cached = $household;
        }

        if ($cached === null) {
            return $household === null
                ? redirect()->route('household.setup')
                : $this->replaceHousehold($request, $household);
        }

        $cached['fridge_capacity'] ??= HouseholdService::DEFAULT_CAPACITY;
        SupabaseSession::setHousehold($cached);

        View::share('authHousehold', $cached);

        return $next($request);
    }

    /**
     * Rumah di session bukan milik user lagi. Request ini ditujukan ke rumah lama, jadi tidak pernah
     * diteruskan ke rumah lain: user dialihkan dan diberi tahu rumah mana yang aktif sekarang.
     *
     * @param  array{id: int, name: string}  $household
     */
    private function replaceHousehold(Request $request, array $household): Response
    {
        // Request latar belakang (daftar live) tidak bisa menampilkan pesan. Session dibiarkan supaya
        // halaman lama tidak diam-diam menulis ke rumah lain; perpindahan terjadi di request halaman berikutnya.
        if ($request->expectsJson()) {
            return redirect()->route('household.setup');
        }

        try {
            $other = $this->households->firstFor(
                (string) SupabaseSession::accessToken(),
                (string) (SupabaseSession::user()['id'] ?? ''),
            );
        } catch (SupabaseException) {
            // Session dibiarkan supaya dicoba lagi, lengkap dengan pemberitahuannya, di request berikutnya.
            return redirect()->route('household.setup')
                ->with('status', 'Koneksi bermasalah saat memeriksa rumah lain. Muat ulang halaman sebentar lagi.');
        }

        if ($other === null) {
            SupabaseSession::forgetHousehold();

            $status = "Kamu sudah tidak terdaftar di {$household['name']}.";

            return redirect()->route('household.setup')
                ->with('status', $request->isMethodSafe() ? $status : "{$status} Perubahan tadi tidak disimpan.");
        }

        SupabaseSession::setHousehold($other);

        $status = "Kamu sudah tidak terdaftar di {$household['name']}. Sekarang di {$other['name']}.";

        return redirect()->route('dashboard')
            ->with('status', $request->isMethodSafe() ? $status : "{$status} Perubahan tadi tidak disimpan.");
    }
}
