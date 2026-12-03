<?php

namespace App\Http\Controllers;

use App\Exceptions\SupabaseException;
use App\Http\Requests\GenerateMealPlanRequest;
use App\Services\FoodItemService;
use App\Services\MealPlanService;
use App\Support\SupabaseSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use RuntimeException;

/**
 * Menu mingguan 7 hari (pagi, siang, malam): navigasi antar minggu, susun otomatis
 * dengan Gemini dari isi kulkas, dan sinkronkan bahan yang belum ada ke daftar belanja.
 */
class MealPlanController extends Controller
{
    public function __construct(
        private MealPlanService $mealPlans,
        private FoodItemService $foodItems,
    ) {}

    public function index(Request $request): View
    {
        $token = (string) SupabaseSession::accessToken();
        $householdId = (int) SupabaseSession::household()['id'];
        $weekStart = $this->mealPlans->resolveWeekStart($request->query('minggu'));
        $fridgeItems = $this->availableFridgeItems($token, $householdId);

        try {
            $plan = $this->mealPlans->forWeek($token, $householdId, $weekStart);
            $loadFailed = false;
        } catch (SupabaseException) {
            [$plan, $loadFailed] = [null, true];
        }

        $expiringCount = count(array_filter(
            $fridgeItems,
            fn (array $item): bool => ($item['sisa_hari'] ?? null) !== null && (int) $item['sisa_hari'] <= 3,
        ));

        $todayOffset = $weekStart->isSameDay(Carbon::today('Asia/Jakarta')->startOfWeek(Carbon::MONDAY))
            ? (int) $weekStart->diffInDays(Carbon::today('Asia/Jakarta'))
            : 0;
        $requestedDay = $request->query('hari');
        $dayIndex = is_numeric($requestedDay)
            ? max(0, min(6, (int) $requestedDay))
            : $todayOffset;

        return view('menu.index', [
            'plan' => $plan,
            'weekStart' => $weekStart,
            'weekEnd' => $weekStart->copy()->addDays(6),
            'prevWeek' => $weekStart->copy()->subWeek()->toDateString(),
            'nextWeek' => $weekStart->copy()->addWeek()->toDateString(),
            'dayIndex' => $dayIndex,
            'fridgeCount' => count($fridgeItems),
            'expiringCount' => $expiringCount,
            'loadFailed' => $loadFailed,
        ]);
    }

    public function generate(GenerateMealPlanRequest $request): RedirectResponse
    {
        $token = (string) SupabaseSession::accessToken();
        $householdId = (int) SupabaseSession::household()['id'];
        $weekStart = $this->mealPlans->resolveWeekStart($request->validated('week_start'));
        $fridgeItems = $this->availableFridgeItems($token, $householdId);

        if ($fridgeItems === []) {
            return redirect()->route('menu.index', ['minggu' => $weekStart->toDateString()])
                ->with('status', 'Tambahkan minimal 1 bahan ke kulkas dulu sebelum menyusun menu mingguan dengan AI.');
        }

        try {
            $result = $this->mealPlans->generateForWeek($token, $householdId, $weekStart, $fridgeItems);
        } catch (RuntimeException $e) {
            return redirect()->route('menu.index', ['minggu' => $weekStart->toDateString()])
                ->with('status', $e->getMessage());
        } catch (SupabaseException) {
            return redirect()->route('menu.index', ['minggu' => $weekStart->toDateString()])
                ->with('status', 'Menu mingguan belum bisa disimpan. Coba lagi sebentar.');
        }

        $shoppingNote = $result['shopping_added'] > 0
            ? " {$result['shopping_added']} bahan yang belum ada di kulkas otomatis masuk ke daftar belanja."
            : ' Semua bahan yang dibutuhkan sudah ada di kulkas atau daftar belanja.';

        return redirect()->route('menu.index', ['minggu' => $weekStart->toDateString()])
            ->with('status', 'Menu 7 hari berhasil disusun dengan AI.'.$shoppingNote);
    }

    public function syncShopping(GenerateMealPlanRequest $request): RedirectResponse
    {
        $token = (string) SupabaseSession::accessToken();
        $householdId = (int) SupabaseSession::household()['id'];
        $weekStart = $this->mealPlans->resolveWeekStart($request->validated('week_start'));
        $fridgeItems = $this->availableFridgeItems($token, $householdId);

        try {
            $added = $this->mealPlans->syncWeekMissingToShoppingList($token, $householdId, $weekStart, $fridgeItems);
        } catch (SupabaseException) {
            return back()->with('status', 'Daftar belanja belum bisa disinkronkan. Coba lagi sebentar.');
        }

        if ($added === null) {
            return redirect()->route('menu.index', ['minggu' => $weekStart->toDateString()])
                ->with('status', 'Susun menu minggu ini dulu sebelum menyinkronkan bahan ke daftar belanja.');
        }

        $message = $added > 0
            ? "{$added} bahan dari menu minggu ini yang belum ada di kulkas ditambahkan ke daftar belanja."
            : 'Semua bahan menu minggu ini sudah ada di kulkas atau sudah tercatat di daftar belanja.';

        return back()->with('status', $message);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function availableFridgeItems(string $token, int $householdId): array
    {
        try {
            return $this->foodItems->list($token, $householdId, 'tersedia', null, null, []);
        } catch (SupabaseException) {
            return [];
        }
    }
}
