<?php

namespace Modules\APIKeys\app\Http\Requests;

use App\Enums\Permission;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreApiKeyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'type' => ['required', 'string', 'in:read,write,admin'],
            'scopes' => ['nullable', 'array'],
            'scopes.*' => ['string', Rule::in(Permission::values())],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'scopes.*.in' => 'Each scope must be a valid permission: '.implode(', ', Permission::values()),
        ];
    }
}
