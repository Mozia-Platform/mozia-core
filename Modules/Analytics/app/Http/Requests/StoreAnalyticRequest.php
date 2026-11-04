<?php

namespace Modules\Analytics\app\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreAnalyticRequest extends FormRequest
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
            'event' => ['required', 'string', 'max:255'],
            'payload' => ['nullable', 'array'],
        ];
    }
}
