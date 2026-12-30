<?php

namespace App\Http\Requests;

use App\Support\SupabaseSession;
use Illuminate\Foundation\Http\FormRequest;

class UpdateFridgeRequest extends FormRequest
{
    /** Form Tambah kulkas di halaman yang sama juga punya kolom "capacity". */
    protected $errorBag = 'fridge';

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
            'capacity' => ['required', 'integer', 'min:1', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'capacity.required' => 'Isi kapasitas kulkas.',
            'capacity.integer' => 'Kapasitas harus angka bulat.',
            'capacity.min' => 'Kapasitas minimal 1 bahan.',
            'capacity.max' => 'Kapasitas maksimal 1.000 bahan.',
        ];
    }
}
