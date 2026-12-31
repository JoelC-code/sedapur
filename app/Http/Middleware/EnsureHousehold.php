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
 * Halaman aplikasi butuh rumah aktif. User yang belum punya rumah diarahkan ke /rumah/mulai.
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
        $switched = false;

        try {
            $cached = $this->households->firstFor($token, $userId, $activeId);
        } catch (SupabaseException $e) {
            if ($household === null) {
                throw $e;
            }

            $cached = $household;
        }

        if($cached === null && $activeId !== null) {
            SupabaseSession::forgetHousehold();

            $cached = $this->households->firstFor($token, $userId, null);
            $switched = $cached !== null;
        }

        if ($cached === null) {
            SupabaseSession::forgetHousehold();

            $redirect = redirect()->route('household.setup');

            return $activeId !== null
                ? $redirect->with('status', "Anda telah dikeluarkan dari {$household['name']}")
                : $redirect;
        }

        $cached['fridge_capacity'] ??= HouseholdService::DEFAULT_CAPACITY;
        SupabaseSession::setHousehold($cached);

        if ($switched) {
            return redirect()->route('dashboard')
                ->with('status', "Anda telah dikeluarkan dari {$household['name']}");
        }

        View::share('authHousehold', $cached);

        return $next($request);
    }
}
