<?php

namespace App\Providers;

use App\Support\SupabaseSession;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureRateLimiting();
    }

    /**
     * Batas percobaan (per menit, kecuali scan per 10 menit), dihitung terpisah untuk tiap halaman.
     *
     * IP bukan patokan utama: penghuni satu kos berbagi IP, dan di server semua pengunjung tercatat dengan
     * IP gateway yang sama. Sebelum login hitungannya per email (atau per link reset), sesudah login per akun.
     */
    private function configureRateLimiting(): void
    {
        foreach (['login' => 6, 'register' => 6, 'forgot-password' => 3] as $name => $perMinute) {
            RateLimiter::for($name, fn (Request $request): array => $this->guestLimits($request, 'email', $perMinute));
        }

        RateLimiter::for('reset-password', fn (Request $request): array => $this->guestLimits($request, 'token_hash', 6));

        foreach (['household-join' => 10, 'menu-generate' => 6, 'recipe-generate' => 6, 'change-password' => 6] as $name => $perMinute) {
            RateLimiter::for($name, fn (Request $request): Limit => Limit::perMinute($perMinute)
                ->by(SupabaseSession::user()['id'] ?? $request->ip()));
        }

        // Upload struk dan foto kulkas berbagi satu hitungan, karena tiap foto memanggil Gemini yang berbayar.
        RateLimiter::for('scan', fn (Request $request): Limit => Limit::perMinutes(10, 10)
            ->by(SupabaseSession::user()['id'] ?? $request->ip()));
    }

    /**
     * Batas per isi field, ditambah batas longgar per IP supaya mencoba banyak email sekaligus tetap tertahan.
     *
     * @return list<Limit>
     */
    private function guestLimits(Request $request, string $field, int $perMinute): array
    {
        $value = $request->input($field);
        $value = is_string($value) ? mb_strtolower(trim($value)) : '';

        return [
            Limit::perMinute($perMinute)->by($field.':'.$value),
            Limit::perMinute(60)->by('ip:'.$request->ip()),
        ];
    }
}
