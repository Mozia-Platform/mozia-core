<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StorePluginRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'plugin_id' => ['required', 'string', 'max:64'],
            'config' => ['sometimes', 'array'],
            'remove_secret_fields' => ['sometimes', 'array'],
            'remove_secret_fields.*' => ['string', 'max:128'],
        ];
    }
}
