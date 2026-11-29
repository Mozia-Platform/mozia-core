<?php

namespace Modules\Apps\app\Http\Requests;

use App\Rules\NoNulCharacter;
use Illuminate\Foundation\Http\FormRequest;

class StoreAppSessionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string|\Illuminate\Contracts\Validation\ValidationRule>>
     */
    public function rules(): array
    {
        return [
            'app_user_id' => ['required', 'integer', 'exists:app_users,id'],
            'device_info' => ['nullable', 'array', new NoNulCharacter],
            'device_info.device_name' => ['nullable', 'string', 'max:255'],
            'device_info.os' => ['nullable', 'string', 'max:255'],
            'device_info.browser' => ['nullable', 'string', 'max:255'],
            'ip_address' => ['nullable', 'ip'],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ];
    }
}
