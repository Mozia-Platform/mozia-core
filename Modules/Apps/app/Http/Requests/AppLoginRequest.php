<?php

namespace Modules\Apps\app\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AppLoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
            'device_info' => ['nullable', 'array'],
            'device_info.device_name' => ['nullable', 'string', 'max:255'],
            'device_info.os' => ['nullable', 'string', 'max:255'],
            'device_info.browser' => ['nullable', 'string', 'max:255'],
        ];
    }
}
