<?php

namespace Modules\Apps\app\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Apps\app\Models\App;

class UpdateAppRequest extends FormRequest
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
                'sometimes',
                'required',
                'string',
                'max:255',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $app = $this->route('app');

                    if (App::nameTaken((string) $value, $app instanceof App ? $app->getKey() : null)) {
                        $fail('An app with this name already exists.');
                    }
                },
            ],
            'description' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
