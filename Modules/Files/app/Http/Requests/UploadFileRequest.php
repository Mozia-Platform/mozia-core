<?php

namespace Modules\Files\app\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Apps\app\Models\App;

class UploadFileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $acl = $this->input('acl');
        if (! is_string($acl)) {
            return;
        }

        try {
            $decoded = json_decode($acl, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return;
        }

        $this->merge(['acl' => $decoded]);
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        $app = $this->route('app');
        $appId = $app instanceof App ? $app->id : null;

        return [
            'file' => ['required', 'file', 'max:51200'], // 50MB max
            'acl' => ['nullable', 'array:read,write'],
            'acl.read' => ['sometimes', 'array:public,users,app_users'],
            'acl.read.public' => ['sometimes', 'boolean'],
            'acl.read.users' => ['sometimes', 'array'],
            'acl.read.users.*' => [
                'integer',
                'distinct',
                Rule::exists('app_users', 'id')->where('app_id', $appId),
            ],
            'acl.read.app_users' => ['sometimes', 'array'],
            'acl.read.app_users.*' => [
                'integer',
                'distinct',
                Rule::exists('app_users', 'id')->where('app_id', $appId),
            ],
            'acl.write' => ['sometimes', 'array:users,app_users'],
            'acl.write.users' => ['sometimes', 'array'],
            'acl.write.users.*' => [
                'integer',
                'distinct',
                Rule::exists('app_users', 'id')->where('app_id', $appId),
            ],
            'acl.write.app_users' => ['sometimes', 'array'],
            'acl.write.app_users.*' => [
                'integer',
                'distinct',
                Rule::exists('app_users', 'id')->where('app_id', $appId),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.required' => 'A file is required.',
            'file.max' => 'The file must not exceed 50MB.',
            'acl.read.users.*.exists' => 'Every file read ACL user must belong to this app.',
            'acl.write.users.*.exists' => 'Every file write ACL user must belong to this app.',
        ];
    }
}
