<?php

namespace App\Http\Requests;

use App\Support\SupabaseSession;
use Illuminate\Foundation\Http\FormRequest;

class UpdateHouseholdCapacityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return SupabaseSession::check() && (SupabaseSession::household()['role'] ?? null) === 'owner';
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'fridge_capacity' => ['required', 'integer', 'min:1', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'fridge_capacity.required' => 'Kapasitas kulkas wajib diisi.',
            'fridge_capacity.integer' => 'Kapasitas kulkas harus berupa angka bulat.',
            'fridge_capacity.min' => 'Kapasitas kulkas minimal 1 bahan.',
            'fridge_capacity.max' => 'Kapasitas kulkas maksimal 1.000 bahan.',
        ];
    }
}
