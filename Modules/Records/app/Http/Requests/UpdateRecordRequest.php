<?php

namespace Modules\Records\app\Http\Requests;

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
}
