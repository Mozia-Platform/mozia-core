<?php

namespace Modules\Apps\app\Http\Requests;

use App\Rules\NoNulCharacter;
use Illuminate\Foundation\Http\FormRequest;

class AppSignupRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'device_info' => ['nullable', 'array', new NoNulCharacter],
            'device_info.device_name' => ['nullable', 'string', 'max:255'],
            'device_info.os' => ['nullable', 'string', 'max:255'],
            'device_info.browser' => ['nullable', 'string', 'max:255'],
        ];
    }
}
