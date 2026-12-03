<?php

namespace App\Http\Requests;

use App\Support\SupabaseSession;
use Illuminate\Foundation\Http\FormRequest;

class StoreFridgeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (SupabaseSession::household()['role'] ?? null) === 'owner';
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:40'],
            'capacity' => ['required', 'integer', 'min:1', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Isi nama kulkas.',
            'name.max' => 'Nama kulkas maksimal 40 karakter.',
            'capacity.required' => 'Isi kapasitas kulkas.',
            'capacity.integer' => 'Kapasitas harus angka bulat.',
            'capacity.min' => 'Kapasitas minimal 1 bahan.',
            'capacity.max' => 'Kapasitas maksimal 1.000 bahan.',
        ];
    }
}
