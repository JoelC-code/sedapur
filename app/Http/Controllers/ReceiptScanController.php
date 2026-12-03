<?php

namespace App\Http\Controllers;

use App\Exceptions\SupabaseException;
use App\Jobs\ProcessReceiptScan;
use App\Models\ReceiptScan;
use App\Services\FoodItemService;
use App\Services\HouseholdService;
use App\Services\SupabaseService;
use App\Support\DemoData;
use App\Support\ReceiptPriceNormalizer;
use App\Support\SupabaseSession;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ReceiptScanController extends Controller
{
    private function userId(): string
    {
        $id = SupabaseSession::user()['id'];

        abort_unless($id && Str::isUuid((string) $id), 401);

        return (string) $id;
    }

    public function upload(
        Request $request,
        SupabaseService $supabase
    ) {
        $request->validate([
            'receipt' => [
                'required',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:5120', // batas bucket receipts: 5 MB
            ],
        ]);

        $accessToken = SupabaseSession::accessToken();

        $userId = $this->userId();

        $file = $request->file('receipt');

        // Create a scan record first so its ID can be
        // included in the Supabase Storage path.
        $scan = ReceiptScan::create([
            'user_id' => $userId,
            'household_id' => (int) SupabaseSession::household()['id'],
            'status' => 'processing',
        ]);

        try {
            $path = $supabase->uploadHouseholdPhoto(
                $accessToken,
                'receipts',
                (int) SupabaseSession::household()['id'],
                $file
            );

            // 1 jam: job antrean bisa tertunda dan dicoba ulang sebelum mengunduh foto.
            $signedUrl = $supabase->createSignedUrl($accessToken, 'receipts', $path, 3600);

            $scan->update([
                'image_path' => $path,
            ]);

            ProcessReceiptScan::dispatch($scan->id, $signedUrl);

            return response()->json([
                'message' => 'Receipt Uploaded Successfully',
                'redirect' => route('scan.processing', $scan),
            ]);
        } catch (\Throwable $e) {

            $scan->update([
                'status' => 'failed',
                'error_message' => 'Unable to upload receipt.',
            ]);

            Log::error('Receipt upload failed', [
                'scan_id' => $scan->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => 'Unable to upload receipt.',
                'redirect' => route('scan.failed', $scan),
            ], 500);
        }
    }

    public function processing(
        Request $request,
        ReceiptScan $scan
    ) {
        abort_unless(
            $scan->user_id === $this->userId(),
            403
        );

        return view('scan.processing', compact('scan'));
    }

    public function status(
        Request $request,
        ReceiptScan $scan
    ) {
        abort_unless(
            $scan->user_id === $this->userId(),
            403
        );

        return response()->json([
            'status' => $scan->status,
            'review_url' => route('scan.review', $scan),
            'failed_url' => route('scan.failed', $scan),
        ]);
    }

    public function review(
        Request $request,
        ReceiptScan $scan
    ) {
        abort_unless(
            $scan->user_id === $this->userId(),
            403
        );

        abort_unless($scan->status === 'completed', 404);

        if (isset($scan->result['saved_at'])) {
            return redirect()->route('fridge.index')->with('status', 'Hasil scan ini sudah disimpan.');
        }

        $result = $scan->result ?? [];

        $rows = $result['items'] ?? [];
        $sessionCap = (int) (SupabaseSession::household()['fridge_capacity'] ?? 50);

        try {
            $cap = app(FoodItemService::class)->capacitySummary(
                (string) SupabaseSession::accessToken(),
                (int) SupabaseSession::household()['id'],
                $sessionCap,
            );
            $capacity = ['used' => $cap['used'], 'max' => $cap['capacity'], 'remaining' => $cap['remaining']];
        } catch (SupabaseException) {
            $capacity = null;
        }

        return view('scan.review', [
            'scan' => $scan,
            'result' => $result,
            'rows' => $rows,
            'capacity' => $capacity,
            'fridgeCapacities' => rescue(fn () => app(FoodItemService::class)->fridgeCapacities(
                (string) SupabaseSession::accessToken(), (int) SupabaseSession::household()['id'],
            ), [], false),
            // Foto asli lewat tautan sementara dari bucket privat, supaya bacaan AI bisa dibandingkan dengan struknya.
            'photoUrl' => $scan->image_path ? rescue(fn () => app(SupabaseService::class)->createSignedUrl(
                (string) SupabaseSession::accessToken(), 'receipts', $scan->image_path, 600,
            ), null, false) : null,
            // Satuan, kategori dan umur simpan dari sumber yang sama dengan Input manual, agar pilihan di kartu scan selalu cocok dengan validasi save().
            'units' => FoodItemService::UNITS,
            'categories' => DemoData::CATEGORIES,
            'shelfDays' => FoodItemService::SHELF_DAYS,
            // Gagal memuat kulkas tidak boleh menggagalkan review; bahan tetap bisa disimpan tanpa kulkas.
            'fridges' => rescue(fn () => app(HouseholdService::class)->fridges(
                (string) SupabaseSession::accessToken(),
                (int) SupabaseSession::household()['id'],
            ), [], false),
        ]);
    }

    public function failed(
        Request $request,
        ReceiptScan $scan
    ) {
        abort_unless(
            $scan->user_id === $this->userId(),
            403
        );

        return view('scan.failed', compact('scan'));
    }

    public function save(
        Request $request,
        ReceiptScan $scan,
        SupabaseService $supabase
    ) {
        abort_unless(
            $scan->user_id === $this->userId(),
            403
        );

        abort_unless($scan->status === 'completed', 404);

        // Back lalu Simpan lagi tidak boleh memasukkan bahan yang sama dua kali.
        if (isset($scan->result['saved_at'])) {
            return redirect()->route('fridge.index')->with('status', 'Hasil scan ini sudah disimpan.');
        }

        $validated = $request->validate([
            'items' => ['required', 'array'],
            'items.*.selected' => ['nullable', 'boolean'],   // <-- add this
            'items.*.name' => ['nullable', 'string', 'max:120'],
            'items.*.quantity' => ['nullable', 'numeric', 'gt:0', 'max:99999999'],
            'items.*.unit_price' => ['nullable', 'integer', 'min:0', 'max:2000000000'],
            'items.*.unit' => ['nullable', Rule::in(FoodItemService::UNITS)],
            'items.*.category' => ['nullable', Rule::in(array_keys(DemoData::CATEGORIES))],
            'items.*.weight_grams' => ['nullable', 'numeric', 'gt:0', 'max:99999999'],
            'items.*.purchased_at' => ['nullable', 'date'],
            'items.*.expires_at' => ['nullable', 'date'],
            'fridge_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $accessToken = SupabaseSession::accessToken();
        $household = SupabaseSession::household();
        $householdId = (int) ($household['id'] ?? 0);
        $sessionCap = (int) ($household['fridge_capacity'] ?? 50);
        abort_if(! is_string($accessToken) || $householdId <= 0, 401);
        $rows = $scan->result['items'] ?? [];
        $payloads = [];

        foreach ($validated['items'] as $index => $submitted) {
            if (! is_array($submitted) || ! isset($submitted['selected'])) {
                continue;
            }

            $original = $rows[$index] ?? null;
            if (! is_array($original) || ! $this->isFood($original['is_food'] ?? false)) {
                continue;
            }

            $name = trim((string) ($submitted['name'] ?? $original['name'] ?? ''));
            if ($name === '') {
                continue;
            }

            $quantity = (float) ($submitted['quantity'] ?? $original['quantity'] ?? 1);
            $unitPrice = ReceiptPriceNormalizer::unitPrice(
                $submitted['unit_price'] ?? $original['unit_price'] ?? 0
            );
            $price = ReceiptPriceNormalizer::lineTotal($quantity, $unitPrice);
            $unit = $this->normalizeUnit((string) ($submitted['unit'] ?? $original['unit'] ?? 'buah'));
            $category = (string) ($submitted['category'] ?? $original['category'] ?? 'lainnya');
            $category = array_key_exists($category, DemoData::CATEGORIES) ? $category : 'lainnya';
            $weight = is_numeric($submitted['weight_grams'] ?? null)
                ? (float) $submitted['weight_grams']
                : null;
            $purchasedAt = $this->validDate(
                $submitted['purchased_at'] ?? now('Asia/Jakarta')->toDateString()
            );
            $expiresAt = $this->validDate($submitted['expires_at'] ?? null);

            if ($expiresAt && $purchasedAt && $expiresAt < $purchasedAt) {
                // withInput(): isian kartu yang sudah diedit user tidak hilang saat validasi gagal.
                return back()->withErrors([
                    'items' => 'Tanggal kedaluwarsa tidak boleh sebelum tanggal beli.',
                ])->withInput();
            }

            if ($quantity <= 0) {
                continue;
            }

            $payloads[] = [
                'household_id' => $householdId,
                'name' => Str::limit($name, 120, ''),
                'category' => $category,
                'quantity' => $quantity,
                'unit' => $unit,
                'weight_grams' => $weight,
                'price' => $price > 0 ? $price : null,
                'purchased_at' => $purchasedAt,
                'expires_at' => $expiresAt,
                'input_source' => 'scan_struk',
                'fridge_id' => isset($validated['fridge_id']) ? (int) $validated['fridge_id'] : null,
            ];
        }

        if ($payloads === []) {
            return back()->withErrors([
                'items' => 'Pilih setidaknya satu bahan makanan untuk disimpan.',
            ])->withInput();
        }

        try {
            $cap = app(FoodItemService::class)->capacitySummary($accessToken, $householdId, $sessionCap, isset($validated['fridge_id']) ? (int) $validated['fridge_id'] : null);
        } catch (SupabaseException) {
            return back()->withErrors([
                'items' => 'Kapasitas kulkas belum dapat diperiksa. Coba lagi sebentar.',
            ])->withInput();
        }

        if (count($payloads) > $cap['remaining']) {
            $message = $cap['remaining'] === 0
                ? "Kapasitas kulkas sudah penuh ({$cap['used']} dari {$cap['capacity']} bahan). Masak atau keluarkan bahan lama terlebih dahulu."
                : "Kapasitas yang terpakai adalah {$cap['used']} dari {$cap['capacity']}. Bahan yang dapat dimasukkan ke dalam kulkas adalah maksimal {$cap['remaining']} bahan (kamu memilih ".count($payloads).' bahan).';

            return back()->withErrors(['items' => $message])->withInput();
        }

        $saved = 0;
        $failures = [];

        foreach ($payloads as $payload) {
            try {
                $inserted = $supabase->insert($accessToken, 'food_items', $payload);

                if (! empty($inserted)) {
                    $saved++;
                } else {
                    $failures[] = $payload['name'];
                    Log::warning('Receipt item insert returned no row.', [
                        'scan_id' => $scan->id,
                        'item' => $payload['name'],
                        'household_id' => $householdId,
                    ]);
                }
            } catch (SupabaseException $e) {
                $failures[] = $payload['name'];
                Log::warning('Receipt item insert failed.', [
                    'scan_id' => $scan->id,
                    'item' => $payload['name'],
                    'household_id' => $householdId,
                    'error_code' => $e->errorCode,
                    'status' => $e->status,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        if ($saved === 0) {
            $detail = $failures === []
                ? 'Pilih setidaknya satu bahan makanan untuk disimpan.'
                : 'Bahan tidak dapat disimpan. Periksa kembali kategori, satuan, dan tanggal.';

            // Sama: kembalikan isian user.
            return back()->withErrors([
                'items' => $detail,
            ])->withInput();
        }

        $scan->update(['result' => [...($scan->result ?? []), 'saved_at' => now()->toIso8601String()]]);

        // 'status' dibaca partials.status di halaman kulkas, jadi pesan sukses benar-benar tampil.
        return redirect()->route('fridge.index', array_filter(['kulkas' => $validated['fridge_id'] ?? null]))->with(
            'status',
            $saved.' bahan berhasil disimpan ke kulkas.'
        );
    }

    private function normalizeUnit(string $unit): string
    {
        return ReceiptPriceNormalizer::unit($unit);
    }

    private function isFood(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'true';
    }

    private function validDate(mixed $date): ?string
    {
        if (! is_string($date) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $date)->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }
}
