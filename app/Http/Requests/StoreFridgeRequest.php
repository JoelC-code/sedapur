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
        ];
    }
}
