<?php

namespace App\Http\Requests;

use App\Support\SupabaseSession;
use Illuminate\Foundation\Http\FormRequest;

class DestroyFridgeRequest extends FormRequest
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
        return [];
    }
}
