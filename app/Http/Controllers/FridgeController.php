<?php

namespace App\Http\Controllers;

use App\Exceptions\SupabaseException;
use App\Http\Requests\StoreFoodItemRequest;
use App\Http\Requests\UpdateFoodItemRequest;
use App\Http\Requests\UpdateFoodItemStatusRequest;
use App\Http\Requests\UseFoodItemRequest;
use App\Services\FoodItemService;
use App\Services\HouseholdService;
use App\Services\TkpiService;
use App\Support\DemoData;
use App\Support\HouseholdMembers;
use App\Support\SupabaseSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;

/**
 * Isi kulkas rumah: daftar, detail, tambah manual, tandai dimasak/dibuang.
 */
class FridgeController extends Controller
{
    private const STATUSES = ['tersedia', 'dimasak', 'dibuang'];

    private const ALREADY_PROCESSED = 'Bahan ini sudah dimasak, dibuang, atau tidak ada lagi di kulkas.';

    public function __construct(private FoodItemService $foodItems) {}

    public function index(Request $request, TkpiService $tkpi, HouseholdService $households, ?int $item = null): View
    {
        $status = in_array($request->query('status'), self::STATUSES, true) ? $request->query('status') : 'tersedia';
        $kategori = array_key_exists((string) $request->query('kategori'), DemoData::CATEGORIES) ? $request->query('kategori') : null;
        $names = array_column(HouseholdMembers::forCurrentHousehold(), 'nama', 'user_id');
        $householdId = SupabaseSession::household()['id'];
        $sessionCap = (int) (SupabaseSession::household()['fridge_capacity'] ?? HouseholdService::DEFAULT_CAPACITY);
        $token = (string) SupabaseSession::accessToken();
        $searchQuery = trim((string) $request->query('q', ''));
        $fridges = [];
        $fridgeId = null;

        try {
            $fridges = $households->fridges($token, $householdId);
            $fridgeId = in_array((int) $request->query('kulkas'), array_column($fridges, 'id'), true) ? (int) $request->query('kulkas') : null;
            $isUnfilteredAvailable = $status === 'tersedia' && $kategori === null && $searchQuery === '' && $fridges === [];
            $items = collect($this->foodItems->list($token, $householdId, $status, $kategori, $request->query('q'), $names, $fridgeId));
            $selected = $item ? $this->foodItems->find($token, $householdId, $item, $names) : null;
            $capSummary = $isUnfilteredAvailable
                ? ['used' => $items->count(), 'capacity' => $sessionCap, 'remaining' => max(0, $sessionCap - $items->count())]
                : $this->foodItems->capacitySummary($token, $householdId, $sessionCap, $fridgeId);
        } catch (SupabaseException) {
            return view('fridge.index', [
                'items' => collect(), 'status' => $status, 'kategori' => $kategori, 'selected' => null,
                'categories' => DemoData::CATEGORIES, 'loadFailed' => true,
                'householdId' => $householdId, 'fridges' => $fridges, 'fridgeId' => $fridgeId,
                'capacity' => ['used' => 0, 'max' => $sessionCap, 'remaining' => $sessionCap],
            ]);
        }

        abort_if($item && ! $selected, 404);

        $perPage = 15;
        $page = min(max(1, (int) $request->query('page', 1)), max(1, (int) ceil($items->count() / $perPage)));
        $pageItems = new LengthAwarePaginator($items->forPage($page, $perPage)->values(), $items->count(), $perPage, $page, [
            'path' => $request->url(),
            'query' => $request->query(),
        ]);

        if ($item === null) {
            // Default "Simpan di" saat review scan: kulkas yang terakhir dibuka.
            $request->session()->put('last_fridge_id', $fridgeId);
        }

        if ($selected) {
            $selected['gizi'] = $tkpi->searchNutrition($selected['nama']);
        }

        return view('fridge.index', [
            'items' => $items,
            'pageItems' => $pageItems,
            'status' => $status,
            'kategori' => $kategori,
            'selected' => $selected,
            'categories' => DemoData::CATEGORIES,
            'loadFailed' => false,
            'householdId' => $householdId,
            'fridges' => $fridges,
            'fridgeId' => $fridgeId,
            'capacity' => [
                'used' => $capSummary['used'],
                'max' => $capSummary['capacity'],
                'remaining' => $capSummary['remaining'],
            ],
        ]);
    }

    public function store(StoreFoodItemRequest $request): RedirectResponse
    {
        $token = (string) SupabaseSession::accessToken();
        $household = SupabaseSession::household();
        $householdId = (int) $household['id'];
        $sessionCap = (int) ($household['fridge_capacity'] ?? HouseholdService::DEFAULT_CAPACITY);

        try {
            $fridgeId = $request->validated('fridge_id');
            $cap = $this->foodItems->capacitySummary($token, $householdId, $sessionCap, $fridgeId === null ? null : (int) $fridgeId);

            if ($cap['remaining'] < 1) {
                return back()->withInput()->with(
                    'status',
                    "Kapasitas kulkas sudah penuh ({$cap['used']}/{$cap['capacity']} bahan). Masak, habiskan, atau keluarkan bahan lama terlebih dahulu.",
                );
            }

            $id = $this->foodItems->create($token, $householdId, $request->validated());
        } catch (SupabaseException $e) {
            $msg = $e->errorCode === 'P0003'
                ? 'Kapasitas kulkas sudah penuh. Masak, habiskan, atau keluarkan bahan lama terlebih dahulu.'
                : 'Bahan belum bisa disimpan. Coba lagi sebentar.';

            return back()->withInput()->with('status', $msg);
        }

        return redirect()->route('fridge.show', $id)->with('status', "{$request->validated('name')} masuk ke kulkas.");
    }

    public function edit(HouseholdService $households, int $item): View|RedirectResponse
    {
        try {
            $data = $this->foodItems->find((string) SupabaseSession::accessToken(), SupabaseSession::household()['id'], $item, []);
            $fridges = $households->fridges((string) SupabaseSession::accessToken(), SupabaseSession::household()['id']);
        } catch (SupabaseException) {
            abort(503, 'Bahan belum bisa dimuat. Coba lagi sebentar.');
        }

        abort_unless($data, 404);

        if ($data['status'] !== 'tersedia') {
            return redirect()->route('fridge.index')->with('status', self::ALREADY_PROCESSED);
        }

        return view('scan.manual', [
            'item' => $data,
            'categories' => DemoData::CATEGORIES,
            'units' => FoodItemService::UNITS,
            'shelfDays' => FoodItemService::SHELF_DAYS,
            'fridges' => $fridges,
        ]);
    }

    public function update(UpdateFoodItemRequest $request, int $item): RedirectResponse
    {
        try {
            $updated = $this->foodItems->update((string) SupabaseSession::accessToken(), SupabaseSession::household()['id'], $item, $request->changes());
        } catch (SupabaseException $e) {
            return back()->withInput()->with('status', $e->errorCode === 'P0003'
                ? 'Kulkas tujuan sudah penuh. Pilih kulkas lain.'
                : 'Perubahan belum bisa disimpan. Coba lagi sebentar.');
        }

        if (! $updated) {
            return redirect()->route('fridge.index')->with('status', self::ALREADY_PROCESSED);
        }

        return redirect()->route('fridge.show', $item)->with('status', 'Perubahan disimpan.');
    }

    public function use(UseFoodItemRequest $request, int $item): RedirectResponse
    {
        try {
            $result = $this->foodItems->use((string) SupabaseSession::accessToken(), $item, (float) $request->validated('amount'));
        } catch (SupabaseException) {
            return back()->with('status', 'Pemakaian belum bisa dicatat. Coba lagi sebentar.');
        }

        // Tidak ada baris berubah: bahan sudah habis/dibuang (mis. tombol terkirim dua kali) atau bukan milik rumah ini.
        if (! $result) {
            return redirect()->route('fridge.index')->with('status', 'Bahan ini sudah habis atau tidak ada lagi di kulkas.');
        }

        return $result['status'] === 'tersedia'
            ? redirect()->route('fridge.show', $item)->with('status', 'Pemakaian dicatat.')
            : redirect()->route('fridge.index')->with('status', 'Bahan habis dipakai dan ditandai dimasak.');
    }

    public function updateStatus(UpdateFoodItemStatusRequest $request, int $item): RedirectResponse
    {
        $status = $request->validated('status');

        try {
            $updated = $this->foodItems->setStatus((string) SupabaseSession::accessToken(), SupabaseSession::household()['id'], $item, $status);
        } catch (SupabaseException) {
            return back()->with('status', 'Status bahan belum bisa diubah. Coba lagi sebentar.');
        }

        if (! $updated) {
            return redirect()->route('fridge.index')->with('status', self::ALREADY_PROCESSED);
        }

        return redirect()->route('fridge.index')->with('status', $status === 'dibuang' ? 'Bahan ditandai dibuang.' : 'Bahan ditandai dimasak.');
    }
}
