<?php

namespace Modules\Apps\app\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * B2.1: an authenticated app user updates THEIR OWN device installation — a token rotation and/or a
 * metadata change. Every field is optional; `app_user_id` and `app_session_id` are never accepted,
 * so ownership and the session binding cannot be changed through this route.
 */
class UpdateSelfInstallationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the controller requires a valid app-user session
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'device_token' => ['sometimes', 'string', 'max:255'],
            'device_type' => ['sometimes', 'string', Rule::in(['ios', 'android', 'web', 'desktop'])],
            'push_type' => ['sometimes', 'nullable', 'string', Rule::in(['fcm', 'apns'])],
            'app_version' => ['sometimes', 'nullable', 'string', 'max:50'],
            'locale' => ['sometimes', 'nullable', 'string', 'max:10'],
        ];
    }
}
