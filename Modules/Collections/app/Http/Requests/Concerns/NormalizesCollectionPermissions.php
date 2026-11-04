<?php

namespace Modules\Collections\app\Http\Requests\Concerns;

/**
 * `boolean` validation accepts "1", 1, "true" and "on", and validated() hands back the
 * raw value, so a grant written that way validated, persisted, and then granted nothing
 * because the permission check compares strictly against true. The API reported success
 * for a permission that was never given. Cast before validation so what is stored is what
 * was asked for.
 */
trait NormalizesCollectionPermissions
{
    protected function prepareForValidation(): void
    {
        foreach (['app_user_permissions', 'public_key_permissions'] as $field) {
            $permissions = $this->input($field);

            if (! is_array($permissions)) {
                continue;
            }

            foreach ($permissions as $action => $value) {
                if (is_bool($value)) {
                    continue;
                }

                $cast = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

                if ($cast !== null) {
                    $permissions[$action] = $cast;
                }
            }

            $this->merge([$field => $permissions]);
        }
    }
}
