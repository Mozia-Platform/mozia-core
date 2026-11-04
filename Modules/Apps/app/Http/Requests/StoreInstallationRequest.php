<?php

namespace Modules\Apps\app\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreInstallationRequest extends FormRequest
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
            'device_token' => ['required', 'string', 'max:255'],
            'device_type' => ['required', 'string', Rule::in(['ios', 'android', 'web', 'desktop'])],
            'app_user_id' => ['nullable', 'integer', 'exists:app_users,id'],
            'app_version' => ['nullable', 'string', 'max:50'],
            'locale' => ['nullable', 'string', 'max:10'],
            'push_type' => ['nullable', 'string', Rule::in(['fcm', 'apns'])],
        ];
    }
}
