<?php

namespace App\Http\Requests;

use App\Services\FoodItemService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

/**
 * Ubah bahan. Field tersembunyi *_original adalah nilai saat form dibuka, supaya jumlah, berat, dan harga
 * yang tidak diubah user tidak menimpa perubahan anggota lain.
 */
class UpdateFoodItemRequest extends StoreFoodItemRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'quantity_original' => ['nullable', 'numeric'],
            'unit_original' => ['nullable', Rule::in(FoodItemService::UNITS)],
            'weight_grams_original' => ['nullable', 'numeric'],
            'price_original' => ['nullable', 'numeric'],
        ];
    }

    /**
     * Kolom yang dikirim ke Supabase. Jumlah dan satuan selalu berpasangan: keduanya dikirim bila salah satu
     * berubah (trigger initial_quantity hanya jalan bila quantity ikut dikirim), keduanya dilewati bila tidak.
     *
     * @return array<string, mixed>
     */
    public function changes(): array
    {
        $values = $this->validated();
        $isUnchanged = isset($values['quantity_original'], $values['unit_original'])
            && (float) $values['quantity'] === (float) $values['quantity_original']
            && $values['unit'] === $values['unit_original'];

        $skipped = $isUnchanged ? ['quantity', 'unit'] : [];

        foreach (['weight_grams', 'price'] as $field) {
            // Bedakan null dan 0 secara eksplisit; bandingkan sebagai float agar "600" sama dengan "600.00".
            if (array_key_exists("{$field}_original", $values)) {
                $curr = $values[$field] ?? null;
                $orig = $values["{$field}_original"];
                $same = ($curr === null && $orig === null)
                    || ($curr !== null && $orig !== null && (float) $curr === (float) $orig);

                if ($same) {
                    $skipped[] = $field;
                }
            }
        }

        return Arr::except($values, ['quantity_original', 'unit_original', 'weight_grams_original', 'price_original', ...$skipped]);
    }
}
