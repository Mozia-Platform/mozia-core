<?php

namespace Modules\Apps\app\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Push-02: write a per-app provider configuration. Secrets arrive here and are stored encrypted;
 * they are never returned. The controller performs authorization.
 */
class StorePushProviderConfigRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // controller authorizes via the App policy / capability
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $provider = (string) $this->input('provider');

        $rules = [
            'provider' => ['required', Rule::in(['fcm', 'apns'])],
            'environment' => ['nullable', Rule::in(['sandbox', 'production'])],
            'enabled' => ['nullable', 'boolean'],
            'metadata' => ['required', 'array'],
            'credentials' => ['required', 'array'],
        ];

        if ($provider === 'fcm') {
            $rules['metadata.project_id'] = ['required', 'string'];
            $rules['credentials.client_email'] = ['required', 'string'];
            $rules['credentials.private_key'] = ['required', 'string'];
        } elseif ($provider === 'apns') {
            $rules['metadata.team_id'] = ['required', 'string'];
            $rules['metadata.key_id'] = ['required', 'string'];
            $rules['metadata.bundle_id'] = ['required', 'string'];
            $rules['credentials.p8_key'] = ['required', 'string'];
        }

        return $rules;
    }
}
