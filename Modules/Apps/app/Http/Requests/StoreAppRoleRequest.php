<?php

namespace Modules\Apps\app\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAppRoleRequest extends FormRequest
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
        $appId = $this->route('app')?->id ?? $this->route('app');

        return [
            'name' => ['required', 'string', 'max:255'],
            'slug' => [
                'required',
                'string',
                'max:255',
                'alpha_dash',
                Rule::unique('app_roles')->where(fn ($query) => $query->where('app_id', $appId)),
            ],
            'permissions' => ['required', 'array'],
            'permissions.*' => ['boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'slug.unique' => 'A role with this slug already exists for this app.',
            'slug.alpha_dash' => 'The role slug may only contain letters, numbers, dashes and underscores.',
        ];
    }
}
