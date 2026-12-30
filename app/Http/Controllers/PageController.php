<?php

namespace App\Http\Controllers;

use App\Exceptions\SupabaseException;
use App\Services\ActivityLogService;
use App\Services\ConsumptionService;
use App\Services\FoodItemService;
use App\Services\FoodWasteService;
use App\Services\FridgeNutritionService;
use App\Services\HouseholdService;
use App\Services\MealPlanService;
use App\Services\RecipeService;
use App\Services\SupabaseService;
use App\Services\WasteSummaryService;
use App\Support\DemoData;
use App\Support\HouseholdMembers;
use App\Support\SupabaseSession;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * Controller tahap frontend: semua halaman memakai DemoData.
 * Saat integrasi Supabase/Gemini/FatSecret, method di sini diganti
 * untuk mengambil data asli tanpa perlu mengubah view.
 */
class PageController extends Controller
{
    public function dashboard(): View
    {
        $items = $this->availableItems();
        $expiring = $items->filter(fn ($i) => $i['sisa_hari'] !== null && $i['sisa_hari'] <= 3)->values();
        $waste = $this->wasteSummary();
        $activities = $this->recentActivities(null, 4);
        $recentCount = array_sum(array_map(fn (array $group): int => count($group['items']), $activities));

        $household = $this->currentHousehold();

        return view('dashboard', [
            'user' => $this->currentUser(),
            'household' => $household,
            'expiring' => $expiring,
            'stats' => [
                'total' => $items->count(),
                // Sama dengan halaman kulkas: jumlah kapasitas semua kulkas, bukan angka lama di session.
                'kapasitas' => rescue(fn (): int => app(FoodItemService::class)->capacitySummary(
                    (string) SupabaseSession::accessToken(),
                    (int) SupabaseSession::household()['id'],
                    $household['kapasitas'],
                )['capacity'], $household['kapasitas'], false),
                'segera' => $expiring->where('sisa_hari', '>=', 0)->count(),
                'lewat' => $expiring->filter(fn ($i) => $i['sisa_hari'] < 0)->count(),
                'terbuang_short' => str_replace('.', ',', round($waste['terbuang'] / 1000, 1)).'rb',
            ],
            'waste' => $waste,
            'aiSummary' => app(WasteSummaryService::class)->forCurrentHousehold(waitForAi: false),
            'todayMenu' => $this->todayMenu(),
            'consumption' => $this->consumptionSummary(),
            'activities' => $activities,
            'activitySummary' => $recentCount > 0 ? $recentCount.' aktivitas terbaru' : 'Lihat aktivitas kulkas',
        ]);
    }

    public function manualInput(): View
    {
        $sessionCap = (int) (SupabaseSession::household()['fridge_capacity'] ?? HouseholdService::DEFAULT_CAPACITY);

        try {
            $cap = app(FoodItemService::class)->capacitySummary(
                (string) SupabaseSession::accessToken(),
                (int) SupabaseSession::household()['id'],
                $sessionCap,
            );
            $fridges = app(HouseholdService::class)->fridges((string) SupabaseSession::accessToken(), (int) SupabaseSession::household()['id']);
        } catch (SupabaseException) {
            $cap = ['used' => 0, 'capacity' => $sessionCap, 'remaining' => $sessionCap];
            $fridges = [];
        }

        return view('scan.manual', [
            'item' => null,
            'categories' => DemoData::CATEGORIES,
            'units' => FoodItemService::UNITS,
            'shelfDays' => FoodItemService::SHELF_DAYS,
            'capacity' => ['used' => $cap['used'], 'max' => $cap['capacity'], 'remaining' => $cap['remaining']],
            'fridgeCapacities' => $fridges === [] ? [] : rescue(fn () => app(FoodItemService::class)->fridgeCapacities(
                (string) SupabaseSession::accessToken(), (int) SupabaseSession::household()['id'],
            ), [], false),
            'fridges' => $fridges,
        ]);
    }

    public function nutrition(Request $request): View
    {
        return view('nutrition.index', ['tab' => $request->query('tab', 'saya'), 'n' => $this->nutritionSummary()]);
    }

    public function waste(): View
    {
        return view('waste.index', ['w' => $this->wasteSummary(), 'ai' => app(WasteSummaryService::class)->forCurrentHousehold()]);
    }

    public function activity(Request $request): View
    {
        $action = in_array($request->query('aksi'), ActivityLogService::ACTIONS, true) ? $request->query('aksi') : null;

        return view('activity.index', ['groups' => $this->recentActivities($action), 'filter' => $action ?? 'semua']);
    }

    public function householdSettings(SupabaseService $supabase, HouseholdService $households): View
    {
        $token = (string) SupabaseSession::accessToken();
        $userId = (string) SupabaseSession::user()['id'];

        try {
            $profile = $supabase->select($token, 'profiles', ['select' => 'email_reminders', 'id' => "eq.{$userId}"])[0] ?? [];
            $myHouseholds = $households->allFor($token, $userId);
            $fridges = $households->fridges($token, (int) SupabaseSession::household()['id']);
        } catch (SupabaseException) {
            [$profile, $myHouseholds, $fridges] = [[], [], []];
        }

        return view('household.settings', [
            'user' => $this->currentUser(),
            'household' => $this->currentHousehold(),
            'presets' => HouseholdService::CAPACITY_PRESETS,
            'emailReminders' => ($profile['email_reminders'] ?? true) !== false,
            'myHouseholds' => $myHouseholds,
            'fridges' => $fridges,
        ]);
    }

    public function emailPreview(): View
    {
        $available = $this->availableItems();
        $recipe = null;

        try {
            $recipes = app(RecipeService::class)->forHousehold(
                (string) SupabaseSession::accessToken(),
                (int) SupabaseSession::household()['id'],
                null,
                $available->all(),
            );
            $recipe = $recipes[0] ?? null;
        } catch (SupabaseException) {
            $recipe = null;
        }

        return view('emails.expiry-reminder', [
            'user' => $this->currentUser(),
            'household' => $this->currentHousehold(),
            'items' => $available->filter(fn ($i) => $i['sisa_hari'] !== null && $i['sisa_hari'] >= 0 && $i['sisa_hari'] <= 3)->values(),
            'recipe' => $recipe,
        ]);
    }

    /**
     * Bahan yang masih tersedia di kulkas rumah aktif, paling cepat kedaluwarsa dulu.
     * Bila Supabase sedang bermasalah, halaman tetap tampil dengan daftar kosong.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function availableItems(): Collection
    {
        try {
            return collect(app(FoodItemService::class)->list(
                (string) SupabaseSession::accessToken(),
                SupabaseSession::household()['id'],
                'tersedia',
                null,
                null,
                array_column(HouseholdMembers::forCurrentHousehold(), 'nama', 'user_id'),
            ));
        } catch (SupabaseException) {
            return collect();
        }
    }

    /**
     * Konsumsi saya dari Supabase; bila gagal, angka nol.
     *
     * @return array<string, mixed>
     */
    private function consumptionSummary(): array
    {
        try {
            return app(ConsumptionService::class)->summary((string) SupabaseSession::accessToken(), (string) SupabaseSession::user()['id']);
        } catch (SupabaseException) {
            return ['hari_ini' => 0, 'target' => ConsumptionService::DAILY_TARGET_KCAL, 'protein' => 0, 'karbo' => 0, 'lemak' => 0, 'minggu' => array_map(fn (int $ago): array => [now('Asia/Jakarta')->subDays($ago)->translatedFormat('D'), 0], range(6, 0)), 'rata_rata' => 0, 'log' => []];
        }
    }

    /**
     * Gizi untuk /gizi: konsumsi saya dan isi kulkas.
     *
     * @return array{konsumsi: array<string, mixed>, kulkas: array<string, mixed>}
     */
    private function nutritionSummary(): array
    {
        try {
            $fridge = app(FridgeNutritionService::class)->summary(
                (string) SupabaseSession::accessToken(),
                SupabaseSession::household()['id'],
                array_column(HouseholdMembers::forCurrentHousehold(), 'nama', 'user_id'),
            );
        } catch (SupabaseException) {
            $fridge = app(FridgeNutritionService::class)->empty();
        }

        return ['konsumsi' => $this->consumptionSummary(), 'kulkas' => $fridge];
    }

    /**
     * Menu hari ini dari jadwal mingguan rumah aktif, atau null bila belum disusun.
     *
     * @return array<string, array<string, mixed>>|null
     */
    private function todayMenu(): ?array
    {
        try {
            return app(MealPlanService::class)->todayMeals(
                (string) SupabaseSession::accessToken(),
                (int) SupabaseSession::household()['id'],
            );
        } catch (SupabaseException) {
            return null;
        }
    }

    /**
     * Analitik food waste rumah aktif. Bila Supabase bermasalah, angka ditampilkan nol.
     *
     * @return array<string, mixed>
     */
    private function wasteSummary(): array
    {
        $service = app(FoodWasteService::class);

        try {
            return $service->summary((string) SupabaseSession::accessToken(), SupabaseSession::household()['id']);
        } catch (SupabaseException) {
            return $service->empty();
        }
    }

    /**
     * Riwayat aktivitas rumah aktif. Bila Supabase bermasalah, halaman tetap tampil tanpa riwayat.
     *
     * @return list<array{hari: string, items: list<array<int, string>>}>
     */
    private function recentActivities(?string $action, int $limit = 100): array
    {
        try {
            return app(ActivityLogService::class)->recent(
                (string) SupabaseSession::accessToken(),
                SupabaseSession::household()['id'],
                $action,
                array_column(HouseholdMembers::forCurrentHousehold(), 'nama', 'user_id'),
                $limit,
            );
        } catch (SupabaseException) {
            return [];
        }
    }

    /**
     * User yang login, dalam bentuk yang sudah dipakai view (nama, panggilan, email, role).
     *
     * @return array{nama: string, panggilan: string, email: string, role: string}
     */
    private function currentUser(): array
    {
        $user = SupabaseSession::user();
        $name = $user['name'] ?? '';

        return [
            'nama' => $name,
            'panggilan' => strtok($name, ' ') ?: $name,
            'email' => $user['email'] ?? '',
            'role' => SupabaseSession::household()['role'] ?? 'member',
        ];
    }

    /**
     * Rumah aktif dengan anggota asli dari Supabase (nama dari public.profiles).
     *
     * @return array{nama: string, kode_undangan: string, members: list<array<string, mixed>>}
     */
    private function currentHousehold(): array
    {
        $household = SupabaseSession::household();

        return [
            'nama' => $household['name'] ?? '',
            'kode_undangan' => $household['invite_code'] ?? null,
            'kapasitas' => (int) ($household['fridge_capacity'] ?? HouseholdService::DEFAULT_CAPACITY),
            'members' => HouseholdMembers::forCurrentHousehold(),
        ];
    }
}
