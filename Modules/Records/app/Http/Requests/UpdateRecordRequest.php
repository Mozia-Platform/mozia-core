<?php

namespace Modules\Records\app\Http\Requests;

use App\Support\PrincipalDTO;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Records\app\Http\Requests\Concerns\NormalizesRecordAcl;

class UpdateRecordRequest extends FormRequest
{
    use NormalizesRecordAcl;

    /**
     * F6: authorize before the body is validated. rules() runs before the controller, so
     * an app user who may not write the record got 422 for an invalid body on an existing
     * id and 404 on a missing one -- an existence oracle. They now get the controller's
     * 404 first, whatever the body; callers who may write keep the 422s.
     *
     * Names are fully qualified so this method stays independent of the imports block.
     */
    public function authorize(): bool
    {
        $app = $this->route('app');
        $collection = $this->route('collection');
        $record = $this->route('record');

        if ($app instanceof \Modules\Apps\app\Models\App
            && $collection instanceof \Modules\Collections\app\Models\Collection
            && $record instanceof \Modules\Records\app\Models\Record) {
            app(\Modules\Records\app\Support\RecordWriteAuthorizer::class)
                ->authorizeUpdate($app, $collection, $record);
        }

        // Anything else is refused by the controller, which asks the same question.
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
     * F4: validated() drops an array whose nested rules all came back empty. Two cases
     * matter for an app user:
     *
     * - `acl: {}` is dropped, so the update leaves the ACL untouched. That stays the
     *   contract: every SDK sends `{}` for an empty ACL object, and it never exposed
     *   anything. It is removed explicitly, so neither the creator-only ACL check nor
     *   RecordService ever sees an `acl` key.
     * - `read: {}` (or a map of unknown keys) is dropped from an otherwise non-empty ACL,
     *   which left one that reads as public. It is kept as an empty map, which
     *   RecordService turns into a grant naming the creator. A non-empty ACL that
     *   validates to nothing is kept as `[]` and refused there.
     *
     * Key and dashboard writers get the output they always did.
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
            if ($acl === []) {
                unset($validated['acl']);

                return data_get($validated, $key, $default);
            }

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
