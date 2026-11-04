<?php

namespace Modules\Records\app\Http\Requests\Concerns;

/**
 * ACL user ids arrive as JSON, typed however the client felt like typing them.
 *
 * The `integer` rule accepts the numeric string "7" and leaves it a string, and the ACL
 * checks compare strictly against an int id — so an un-normalised "7" would validate,
 * persist, and then silently grant nothing. Cast before validation so the stored ACL and
 * the comparison agree.
 */
trait NormalizesRecordAcl
{
    protected function prepareForValidation(): void
    {
        $acl = $this->input('acl');

        if (! is_array($acl)) {
            return;
        }

        foreach (['read', 'write'] as $mode) {
            foreach (['users', 'app_users', 'dashboard_users'] as $space) {
                $ids = $acl[$mode][$space] ?? null;

                if (! is_array($ids)) {
                    continue;
                }

                $acl[$mode][$space] = array_values(array_map(
                    static fn (mixed $id): mixed => is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : $id,
                    $ids,
                ));
            }
        }

        $this->merge(['acl' => $acl]);
    }
}
