<?php

namespace Modules\Records\app\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Records\app\Http\Requests\Concerns\NormalizesRecordAcl;

class StoreRecordRequest extends FormRequest
{
    use NormalizesRecordAcl;

    /**
     * F6: authorize before the body is validated. rules() runs before the controller, so
     * an app user who may not create in the collection got 422 for an invalid body on an
     * existing collection and 404 on a missing one. They now get the controller's 404
     * first, whatever the body; callers who may create keep the 422s.
     *
     * Names are fully qualified so this method stays independent of the imports block.
     */
    public function authorize(): bool
    {
        $app = $this->route('app');
        $collection = $this->route('collection');

        if ($app instanceof \Modules\Apps\app\Models\App
            && $collection instanceof \Modules\Collections\app\Models\Collection) {
            app(\Modules\Records\app\Support\RecordWriteAuthorizer::class)
                ->authorizeCreate($app, $collection);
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
            'data' => ['required', 'array'],
            // Every accepted ACL key needs a rule: validated() rebuilds the payload from
            // the rule keys, so an undeclared one is silently dropped and the record is
            // stored with an ACL the caller never asked for. `write.public` is absent on
            // purpose -- nothing in the model honours it.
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
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'data.required' => 'Record data is required.',
            'data.array' => 'Record data must be a JSON object.',
        ];
    }
}
