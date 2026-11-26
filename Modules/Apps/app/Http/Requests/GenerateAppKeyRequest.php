<?php

namespace Modules\Apps\app\Http\Requests;

use App\Enums\AppKeyType;
use App\Enums\Permission;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GenerateAppKeyRequest extends FormRequest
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
            'key_type' => ['required', 'string', Rule::in(AppKeyType::values())],
            // A label that tells keys of the same type apart ("Production server").
            // Omitted: the key is named after its type.
            'name' => ['sometimes', 'nullable', 'string', 'max:100'],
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
            'key_type.in' => 'Invalid key type. Must be one of: '.implode(', ', AppKeyType::values()),
            'scopes.*.in' => 'Invalid scope. Must be a valid permission string.',
        ];
    }
}
