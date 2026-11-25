<?php

namespace Modules\Apps\app\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Apps\app\Models\App;

class StoreAppRequest extends FormRequest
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
            'name' => [
                'required',
                'string',
                'max:255',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $slug = \Illuminate\Support\Str::slug((string) $value);

                    $slugExists = App::query()
                        ->where('slug', $slug)
                        ->whereNull('deleted_at')
                        ->exists();

                    if ($slugExists) {
                        $fail('An app with this name already exists.');
                    }
                },
            ],
            'description' => ['nullable', 'string', 'max:1000'],
            // Also issue a server key (rest_api_key) with the app; off by default.
            'with_server_key' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'The app name is required.',
            'name.max' => 'The app name must not exceed 255 characters.',
            'description.max' => 'The app description must not exceed 1000 characters.',
        ];
    }
}
