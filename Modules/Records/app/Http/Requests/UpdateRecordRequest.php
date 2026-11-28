<?php

namespace Modules\Records\app\Http\Requests;

use App\Support\PrincipalDTO;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Records\app\Http\Requests\Concerns\NormalizesRecordAcl;

class UpdateRecordRequest extends FormRequest
{
    use NormalizesRecordAcl;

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
            'data' => ['sometimes', 'required', 'array'],
            // Mirrors StoreRecordRequest: the two paths must accept the same ACL shape,
            // and every key needs a rule or validated() drops it. ACL ids are typed so a
            // string id cannot create a collaborator who silently cannot write.
            'acl' => ['nullable', 'array'],
            'acl.read' => ['nullable', 'array'],
            'acl.read.public' => ['nullable', 'boolean'],
            // `users` is the legacy key and means app users. `app_users` and
            // `dashboard_users` are the explicit ones; every accepted key needs a rule
            // or validated() drops it and the grant silently never lands.
            'acl.read.users' => ['nullable', 'array'],
            'acl.read.users.*' => ['numeric', 'integer'],
            'acl.read.app_users' => ['nullable', 'array'],
            'acl.read.app_users.*' => ['numeric', 'integer'],
            'acl.read.dashboard_users' => ['nullable', 'array'],
            'acl.read.dashboard_users.*' => ['numeric', 'integer'],
            'acl.read.roles' => ['nullable', 'array'],
            'acl.write' => ['nullable', 'array'],
            'acl.write.users' => ['nullable', 'array'],
            'acl.write.users.*' => ['numeric', 'integer'],
            'acl.write.app_users' => ['nullable', 'array'],
            'acl.write.app_users.*' => ['numeric', 'integer'],
            'acl.write.dashboard_users' => ['nullable', 'array'],
            'acl.write.dashboard_users.*' => ['numeric', 'integer'],
            'acl.write.roles' => ['nullable', 'array'],
            'acl.field_access' => ['nullable', 'array'],
        ];
    }

    /**
     * F4: validated() drops an array whose nested rules all came back empty, so `acl: {}`
     * vanished and the update left the ACL untouched, and `read: {}` vanished from an
     * otherwise valid ACL and left one that reads as public. For an app user, keep both as
     * the empty map that was sent: RecordService refuses an empty ACL, and an empty `read`
     * stays the owner-only grant it reads as. Key and dashboard writers get the output
     * they always did.
     *
     * @param  array|int|string|null  $key
     * @param  mixed  $default
     * @return mixed
     */
    public function validated($key = null, $default = null)
    {
        $validated = parent::validated();
        $principal = $this->attributes->get('principal');
        $acl = $this->input('acl');

        if ($principal instanceof PrincipalDTO && $principal->isAppUser() && is_array($acl)) {
            if (! is_array($validated['acl'] ?? null)) {
                $validated['acl'] = [];
            }

            if (is_array($acl['read'] ?? null) && ! isset($validated['acl']['read'])) {
                $validated['acl']['read'] = [];
            }
        }

        return data_get($validated, $key, $default);
    }
}
