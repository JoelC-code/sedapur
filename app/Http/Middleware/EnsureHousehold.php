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

        try {
            $cached = $this->households->firstFor(
                (string) SupabaseSession::accessToken(),
                (string) ($user['id'] ?? ''),
                $household['id'] ?? null,
            );
        } catch (SupabaseException $e) {
            if ($household === null) {
                throw $e;
            }

            $cached = $household;
        }

        if($cached === null) {
            SupabaseSession::forgetHousehold();

            return redirect()->route('household.setup');
        }

        $cached['fridge_capacity'] ??= HouseholdService::DEFAULT_CAPACITY;
        SupabaseSession::setHousehold($cached);

        View::share('authHousehold', $cached);

        return $next($request);
    }
}
