<?php

namespace App\Http\Requests;

use App\Support\SupabaseSession;
use Illuminate\Foundation\Http\FormRequest;

class UpdateProfileRequest extends FormRequest
{
    /** Form Kulkas di halaman yang sama juga punya kolom "name". */
    protected $errorBag = 'profile';

    public function authorize(): bool
    {
        return SupabaseSession::check();
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['name' => trim((string) $this->input('name'))]);
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:80'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Nama tampilan wajib diisi.',
            'name.max' => 'Nama tampilan maksimal 80 karakter.',
        ];
    }
}
