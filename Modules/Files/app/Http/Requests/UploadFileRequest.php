<?php

namespace Modules\Files\app\Http\Requests;

use App\Rules\NoNulCharacter;
use App\Support\PrincipalDTO;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppUser;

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
     * R4: for an app-user uploader the ACL ids carry no existence rule. A 422 for an id
     * that is not a user of the app and a 201 for one that is told any app user which ids
     * exist. Their ACL is instead stored by aclToStore(), which drops those ids silently,
     * so the answer is the same and no grant waits for a future user to take the id.
     * Secret keys and dashboard members keep the 422: they may see the roster anyway.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $app = $this->route('app');
        $appId = $app instanceof App ? $app->id : null;

        $id = $this->uploaderIsAppUser()
            ? ['integer', 'distinct']
            : ['integer', 'distinct', Rule::exists('app_users', 'id')->where('app_id', $appId)];

        return [
            'file' => ['required', 'file', 'max:51200'], // 50MB max
            // O24 (PGC-10): a NUL (U+0000) in any key or string of the ACL is a 422. The
            // id lists may arrive as objects, whose keys are stored as sent, and a NUL key
            // stored in files.acl would make PostgreSQL's jsonb refuse the whole ACL.
            'acl' => ['nullable', 'array:read,write', new NoNulCharacter],
            'acl.read' => ['sometimes', 'array:public,users,app_users'],
            'acl.read.public' => ['sometimes', 'boolean'],
            'acl.read.users' => ['sometimes', 'array'],
            'acl.read.users.*' => $id,
            'acl.read.app_users' => ['sometimes', 'array'],
            'acl.read.app_users.*' => $id,
            'acl.write' => ['sometimes', 'array:users,app_users'],
            'acl.write.users' => ['sometimes', 'array'],
            'acl.write.users.*' => $id,
            'acl.write.app_users' => ['sometimes', 'array'],
            'acl.write.app_users.*' => $id,
        ];
    }

    /**
     * The validated ACL as it should be stored. For an app-user uploader, ids that are not
     * users of this app are left out; everything else is kept as sent. The file response
     * never carries the ACL, so the uploader cannot tell which ids were kept. For other
     * uploaders rules() already refused such ids, and the ACL is returned unchanged.
     *
     * @return array<string, mixed>|null
     */
    public function aclToStore(): ?array
    {
        $acl = $this->validated('acl');

        if (! is_array($acl) || ! $this->uploaderIsAppUser()) {
            return is_array($acl) ? $acl : null;
        }

        $named = [];

        foreach (['read', 'write'] as $side) {
            foreach (['users', 'app_users'] as $space) {
                if (is_array($acl[$side][$space] ?? null)) {
                    $named = array_merge($named, $acl[$side][$space]);
                }
            }
        }

        $named = array_values(array_unique(array_map(
            static fn (mixed $id): int => (int) $id,
            $named,
        )));

        $app = $this->route('app');

        $known = $named === [] || ! $app instanceof App
            ? []
            : AppUser::query()
                ->where('app_id', $app->id)
                ->whereIn('id', $named)
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();

        foreach (['read', 'write'] as $side) {
            foreach (['users', 'app_users'] as $space) {
                if (is_array($acl[$side][$space] ?? null)) {
                    $acl[$side][$space] = array_values(array_filter(
                        $acl[$side][$space],
                        static fn (mixed $id): bool => in_array((int) $id, $known, true),
                    ));
                }
            }
        }

        return $acl;
    }

    protected function uploaderIsAppUser(): bool
    {
        $principal = $this->attributes->get('principal');

        return $principal instanceof PrincipalDTO && $principal->isAppUser();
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
