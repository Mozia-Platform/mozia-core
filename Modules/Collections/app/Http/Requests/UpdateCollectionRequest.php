<?php

namespace Modules\Collections\app\Http\Requests;

use App\Rules\NoNulCharacter;
use App\Support\Schema\CollectionSchemaValidator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Http\Requests\Concerns\AuthorizesCollectionWrite;
use Modules\Collections\app\Http\Requests\Concerns\NormalizesCollectionPermissions;
use Modules\Collections\app\Http\Requests\Concerns\ValidatesUniqueCollectionName;
use Modules\Collections\app\Models\Collection;
use Modules\Collections\app\Services\CollectionService;

class UpdateCollectionRequest extends FormRequest
{
    use AuthorizesCollectionWrite;
    use NormalizesCollectionPermissions;
    use ValidatesUniqueCollectionName;

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $collection = $this->route('collection');

        return [
            'name' => [
                'sometimes', 'required', 'string', 'max:255',
                ...$this->uniqueCollectionNameRules($collection instanceof Collection ? $collection : null),
            ],
            // O24: stored as JSON, so a NUL in any key or string (ruled or not) is refused.
            'schema' => ['nullable', 'array', new NoNulCharacter],
            // validated() keeps only keys with a rule, so without this the flag that
            // RecordSchemaValidator honours was dropped. Absent still means not strict.
            'schema.strict' => ['nullable', 'boolean'],
            'schema.fields' => ['nullable', 'array'],
            'schema.fields.*.name' => ['required_with:schema.fields', 'string'],
            'schema.fields.*.type' => ['required_with:schema.fields', 'string'],
            'schema.fields.*.required' => ['nullable', 'boolean'],
            'schema.fields.*.indexed' => ['nullable', 'boolean'],
            'schema.fields.*.target_collection' => ['nullable', 'string', 'max:255'],
            'schema.fields.*.mode' => ['nullable', 'string'],
            // Kept so validated() still carries the key: CollectionSchemaValidator refuses a
            // new or changed non-null value (A2) with one message, whatever its type, and
            // accepts a stored rule sent back unchanged.
            'schema.fields.*.on_delete' => ['nullable'],
            'migration_description' => ['nullable', 'string', 'max:255'],
            // App-user permissions are default-deny: an omitted column, an omitted
            // action, or anything other than boolean true keeps the collection
            // server-only. Only principals that may manage collections reach this
            // request -- public key types hold collections.read and nothing more.
            // ADR 0001 — the generic access policy; validated by CollectionAccessPolicyValidator.
            'access_policy' => ['nullable', 'array'],
            'app_user_permissions' => ['nullable', 'array', new NoNulCharacter],
            'app_user_permissions.create' => ['nullable', 'boolean'],
            'app_user_permissions.read' => ['nullable', 'boolean'],
            'app_user_permissions.update' => ['nullable', 'boolean'],
            'app_user_permissions.delete' => ['nullable', 'boolean'],
            // Public-key access is a separate, narrower grant than app-user access:
            // these keys ship inside clients, so anyone can extract one. Only `read` is
            // accepted -- a write action here is rejected rather than silently ignored,
            // because no public key type holds a write capability anywhere.
            'public_key_permissions' => ['nullable', 'array', new NoNulCharacter],
            'public_key_permissions.read' => ['nullable', 'boolean'],
            'public_key_permissions.create' => ['prohibited'],
            'public_key_permissions.update' => ['prohibited'],
            'public_key_permissions.delete' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.unique' => CollectionService::DUPLICATE_NAME_MESSAGE,
            'public_key_permissions.create.prohibited' => 'Public app keys cannot be granted write access.',
            'public_key_permissions.update.prohibited' => 'Public app keys cannot be granted write access.',
            'public_key_permissions.delete.prohibited' => 'Public app keys cannot be granted write access.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty() || ! $this->has('schema')) {
                return;
            }

            $app = $this->route('app');
            $collection = $this->route('collection');

            if (! $app instanceof App) {
                return;
            }

            try {
                app(CollectionSchemaValidator::class)->validate(
                    $this->validated('schema'),
                    $app,
                    $collection instanceof Collection ? $collection : null,
                );
            } catch (\Illuminate\Validation\ValidationException $exception) {
                foreach ($exception->errors() as $key => $messages) {
                    foreach ($messages as $message) {
                        $validator->errors()->add($key, $message);
                    }
                }
            }
        });
    }
}
