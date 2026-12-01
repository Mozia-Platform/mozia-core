<?php

namespace Modules\Apps\app\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * B2.1: an authenticated app user registers THEIR OWN device installation.
 *
 * There is deliberately no `app_user_id` here: the owner is taken from the authenticated session by
 * the controller, never from the body, so a client can never bind a device to another user.
 */
class StoreSelfInstallationRequest extends FormRequest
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
            'device_token' => ['required', 'string', 'max:255'],
            'device_type' => ['required', 'string', Rule::in(['ios', 'android', 'web', 'desktop'])],
            'push_type' => ['nullable', 'string', Rule::in(['fcm', 'apns'])],
            'app_version' => ['nullable', 'string', 'max:50'],
            'locale' => ['nullable', 'string', 'max:10'],
        ];
    }
}
