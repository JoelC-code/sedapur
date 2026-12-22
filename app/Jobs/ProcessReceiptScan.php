<?php

namespace App\Jobs;

use App\Models\ReceiptScan;
use App\Services\GeminiReceiptService;
use App\Services\NutritionLookupService;
use App\Support\DemoData;
use App\Support\ReceiptPriceNormalizer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessReceiptScan implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 150;

    public function __construct(
        public int $scanId,
        public string $signedUrl
    ) {}

    public function handle(
        GeminiReceiptService $gemini,
        NutritionLookupService $nutrition,
    ): void {
        $scan = ReceiptScan::findOrFail($this->scanId);

        $image = Http::timeout(30)->get($this->signedUrl)->throw()->body();

        $mimeType = match (pathinfo($scan->image_path, PATHINFO_EXTENSION)) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => throw new \RuntimeException('Unsupported image type'),
        };

        $result = $gemini->extract($image, $mimeType);

        if (empty($result['items'])) {
            // Foto tanpa bahan tetap kosong bila dicoba ulang: langsung gagal, jangan panggil Gemini 3 kali.
            $this->fail(new \RuntimeException('No receipt items detected.'));

            return;
        }

        $result['total'] = ReceiptPriceNormalizer::receiptTotal($result['total'] ?? 0);
        $result['purchase_date'] = $this->plausibleDate($result['purchase_date'] ?? null);

        // Lookup gizi (FatSecret bisa 8 dtk per bahan) dibatasi supaya struk panjang tidak melewati $timeout job;
        // bahan sesudah batas tetap tersimpan, hanya tanpa info gizi.
        $nutritionUntil = now()->addSeconds(60);

        foreach ($result['items'] as &$item) {
            if (! is_array($item)) {
                continue;
            }

            $quantity = is_numeric($item['quantity'] ?? null) && (float) $item['quantity'] > 0 ? (float) $item['quantity'] : 1;
            $unitPrice = ReceiptPriceNormalizer::unitPrice($item['unit_price'] ?? 0);
            $lineTotal = ReceiptPriceNormalizer::unitPrice($item['total_price'] ?? 0);

            // Total baris adalah angka yang tercetak di struk, jadi itu yang dipercaya. Harga satuan dihitung
            // ulang bila kosong atau tidak cocok ("TELUR 10BTR 28.000" kadang terbaca harga satuan 28.000).
            if ($lineTotal > 0 && abs($quantity * $unitPrice - $lineTotal) > $lineTotal * 0.01) {
                $unitPrice = (int) round($lineTotal / $quantity);
            }

            $unit = ReceiptPriceNormalizer::unit($item['unit'] ?? 'buah');

            // "1 500 ml x 7.000": ukuran kemasan kadang terbaca sebagai jumlah, sehingga totalnya melebihi total struk.
            if ($result['total'] > 0 && in_array($unit, ['g', 'ml'], true) && $quantity * $unitPrice > $result['total']) {
                $unitPrice = (int) round($unitPrice / $quantity);
            }

            $category = (string) ($item['category'] ?? 'lainnya');
            $item['quantity'] = $quantity;
            $item['unit'] = $unit;
            $item['unit_price'] = $unitPrice;
            $item['total_price'] = ReceiptPriceNormalizer::lineTotal($quantity, $unitPrice);
            $item['weight_grams'] = ReceiptPriceNormalizer::totalWeight($item['weight_grams'] ?? null, $quantity, $unit);
            $item['category'] = array_key_exists($category, DemoData::CATEGORIES) ? $category : 'lainnya';

            if (($item['is_food'] ?? false) !== true) {
                $item['nutrition'] = null;

                continue;
            }

            $ingredientName = trim(
                (string) ($item['name'] ?? '')
            );

            if ($ingredientName === '' || now()->greaterThan($nutritionUntil)) {
                $item['nutrition'] = null;

                continue;
            }

            try {
                $item['nutrition'] = $nutrition->search(
                    $ingredientName
                );
            } catch (Throwable $e) {
                Log::warning('Nutrition lookup failed.', [
                    'scan_id' => $scan->id,
                    'ingredient' => $ingredientName,
                    'error' => $e->getMessage(),
                ]);

                $item['nutrition'] = null;
            }
        }

        unset($item);

        $scan->update([
            'status' => 'completed',
            'result' => $result,
            'error_message' => null,
        ]);
    }

    /**
     * Tanggal beli menjadi dasar tanggal kedaluwarsa awal. Tahun yang salah baca ("17/12/26" jadi 2062 atau 2025)
     * membuat bahan langsung kedaluwarsa atau tidak pernah, jadi hanya tanggal 60 hari terakhir yang dipakai.
     */
    private function plausibleDate(mixed $date): ?string
    {
        if (! is_string($date) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return null;
        }

        $parsed = rescue(fn () => Carbon::createFromFormat('!Y-m-d', $date, 'Asia/Jakarta'), null, false);
        $today = now('Asia/Jakarta')->startOfDay();

        return $parsed && $parsed->toDateString() === $date
            && $parsed->lte($today) && $parsed->gte($today->copy()->subDays(60))
            ? $parsed->toDateString()
            : null;
    }

    public function failed(?Throwable $exception): void
    {
        ReceiptScan::whereKey($this->scanId)
            ->update([
                'status' => 'failed',
                'error_message' => 'Receipt processing failed.',
            ]);
    }
}
