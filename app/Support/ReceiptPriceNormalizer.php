<?php

namespace App\Support;

use App\Services\FoodItemService;

class ReceiptPriceNormalizer
{
    /**
     * Ejaan lain dari satuan yang sama, dipakai scan struk, scan kulkas, resep dan menu.
     * Hanya ejaan yang artinya sama persis: takaran dapur (sdm, siung, lembar) sengaja tidak ada di sini.
     */
    private const UNIT_ALIASES = [
        'gr' => 'g', 'grm' => 'g', 'gram' => 'g', 'grams' => 'g',
        'kgm' => 'kg', 'kilo' => 'kg', 'kilogram' => 'kg', 'kilogramm' => 'kg',
        'ltr' => 'l', 'liter' => 'l', 'litre' => 'l', 'lt' => 'l',
        'mililiter' => 'ml', 'milliliter' => 'ml', 'millilitre' => 'ml',
        'btr' => 'butir',
        'pcs' => 'buah', 'pc' => 'buah', 'piece' => 'buah', 'biji' => 'buah', 'bh' => 'buah',
        'pack' => 'bungkus', 'packs' => 'bungkus', 'packaging' => 'bungkus', 'pak' => 'bungkus',
        'bks' => 'bungkus', 'sachet' => 'bungkus', 'pouch' => 'bungkus',
        'btl' => 'botol', 'bottle' => 'botol',
        'klg' => 'kaleng', 'can' => 'kaleng',
        'box' => 'kotak', 'dus' => 'kotak', 'carton' => 'kotak', 'karton' => 'kotak',
        'bunch' => 'ikat',
    ];

    /** Satuan baku (FoodItemService::UNITS) untuk ejaan apa pun, atau null bila bukan satuan yang dikenal. */
    public static function knownUnit(mixed $value): ?string
    {
        $unit = mb_strtolower(trim((string) $value));
        $unit = self::UNIT_ALIASES[$unit] ?? $unit;

        return in_array($unit, FoodItemService::UNITS, true) ? $unit : null;
    }

    public static function unit(mixed $value): string
    {
        return self::knownUnit($value) ?? 'buah';
    }

    /**
     * weight_grams di aplikasi adalah berat semua bahan saat ditambahkan, sedangkan Gemini membaca ukuran
     * satu kemasan dari label (6 kaleng x 189 ml). Untuk satuan takaran (g, ml, ...) jumlahnya sudah beratnya.
     */
    public static function totalWeight(mixed $perUnit, float $quantity, string $unit): ?float
    {
        if (! is_numeric($perUnit) || (float) $perUnit <= 0) {
            return null;
        }

        return in_array($unit, FoodItemService::MEASURED_UNITS, true)
            ? (float) $perUnit
            : round((float) $perUnit * $quantity, 2);
    }

    public static function unitPrice(mixed $value): int
    {
        return self::parseRupiah($value);
    }

    public static function lineTotal(mixed $quantity, mixed $unitPrice): int
    {
        $quantity = is_numeric($quantity) ? (float) $quantity : 0;
        $unitPrice = self::unitPrice($unitPrice);

        return $quantity > 0 && $unitPrice > 0
            ? (int) round($quantity * $unitPrice)
            : 0;
    }

    public static function receiptTotal(mixed $value): int
    {
        return self::parseRupiah($value);
    }

    private static function parseRupiah(mixed $value): int
    {
        if ($value === null || $value === '' || is_bool($value)) {
            return 0;
        }

        if (is_int($value)) {
            return max(0, $value);
        }

        if (is_float($value)) {
            if ($value <= 0) {
                return 0;
            }

            // Gemini kadang membaca pemisah ribuan "48.400" sebagai angka desimal JSON 48.4 atau 39.0.
            return $value < 1000
                ? (int) round($value * 1000)
                : (int) round($value);
        }

        $raw = trim((string) $value);
        $raw = preg_replace('/^(?:rp\.?\s*)/iu', '', $raw) ?? $raw;
        $raw = trim($raw);

        if ($raw === '' || str_starts_with($raw, '-')) {
            return 0;
        }

        // Format ribuan lengkap Indonesia/internasional, mis. "48.400", "48.400,00", "1.250.000".
        if (preg_match('/^(\d{1,3}(?:[.,]\d{3})+)(?:[.,]\d{1,2})?$/', $raw, $matches)) {
            return (int) preg_replace('/[^0-9]/', '', $matches[1]);
        }

        // Angka bulat murni dalam string, mis. "48400" atau "200".
        if (preg_match('/^\d+$/', $raw)) {
            return (int) $raw;
        }

        // Angka desimal dalam string, mis. "48400.00" atau "48.4".
        if (preg_match('/^(\d+)[.,](\d{1,2})$/', $raw, $matches)) {
            $number = (float) ($matches[1].'.'.$matches[2]);

            if ($number <= 0) {
                return 0;
            }

            if ($number >= 1000 || (int) $matches[2] === 0) {
                return (int) round($number);
            }

            return (int) round($number * 1000);
        }

        $digits = preg_replace('/[^0-9]/', '', $raw);

        return $digits === null || $digits === '' ? 0 : (int) $digits;
    }
}
