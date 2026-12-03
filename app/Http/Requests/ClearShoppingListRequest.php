<?php

namespace App\Http\Requests;

use App\Support\SupabaseSession;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ClearShoppingListRequest extends FormRequest
{
    public function authorize(): bool
    {
        return SupabaseSession::check();
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'group' => ['required', 'string', Rule::in(['unchecked', 'checked'])],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'group.required' => 'Kelompok daftar belanja wajib dipilih.',
            'group.in' => 'Kelompok daftar belanja tidak valid.',
        ];
    }
}
