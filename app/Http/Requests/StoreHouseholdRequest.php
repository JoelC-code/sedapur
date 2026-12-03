<?php

namespace App\Http\Requests;

use App\Support\SupabaseSession;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreHouseholdRequest extends FormRequest
{
    public function authorize(): bool
    {
        return SupabaseSession::check();
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['name' => trim((string) $this->input('name'))]);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:80'],
            'fridge_capacity' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Nama rumah wajib diisi.',
            'name.max' => 'Nama rumah maksimal 80 karakter.',
            'fridge_capacity.integer' => 'Kapasitas kulkas harus berupa angka bulat.',
            'fridge_capacity.min' => 'Kapasitas kulkas minimal 1 bahan.',
            'fridge_capacity.max' => 'Kapasitas kulkas maksimal 1.000 bahan.',
        ];
    }
}
