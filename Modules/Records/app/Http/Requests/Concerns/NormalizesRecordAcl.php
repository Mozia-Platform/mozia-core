<?php

namespace Modules\Records\app\Http\Requests\Concerns;

use Illuminate\Validation\Validator;

/**
 * ACL user ids arrive as JSON, typed however the client felt like typing them.
 *
 * The `integer` rule accepts the numeric string "7" and leaves it a string, and the ACL
 * checks compare strictly against an int id — so an un-normalised "7" would validate,
 * persist, and then silently grant nothing. Cast before validation so the stored ACL and
 * the comparison agree.
 *
 * O24 (Core 1.2.0): a NUL character (U+0000) anywhere in the ACL -- a role, a field name
 * under `field_access`, any key -- is refused with a 422, as RecordSchemaValidator refuses
 * one in record data. PostgreSQL's jsonb cannot store it (22P05, a 500); MySQL and MariaDB
 * stored it. The error names where it is, at most two levels deep (`acl.read.roles`,
 * `acl.field_access.<principal>`), never the value.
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

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            foreach ($this->aclNulErrors($this->input('acl')) as $field => $message) {
                $validator->errors()->add($field, $message);
            }
        });
    }

    /**
     * @return array<string, string> field => message
     */
    protected function aclNulErrors(mixed $acl): array
    {
        if (! is_array($acl)) {
            return is_string($acl) && str_contains($acl, "\0") ? ['acl' => self::aclNulMessage('acl')] : [];
        }

        $errors = [];

        foreach ($acl as $side => $grants) {
            if (is_string($side) && str_contains($side, "\0")) {
                $errors['acl'] = 'ACL keys must not contain the NUL character (\\u0000).';

                continue;
            }

            if (! is_array($grants)) {
                if (self::aclContainsNul($grants)) {
                    $errors["acl.{$side}"] = self::aclNulMessage("acl.{$side}");
                }

                continue;
            }

            foreach ($grants as $key => $value) {
                if (is_string($key) && str_contains($key, "\0")) {
                    $errors["acl.{$side}"] = 'ACL keys must not contain the NUL character (\\u0000).';
                } elseif (self::aclContainsNul($value)) {
                    $errors["acl.{$side}.{$key}"] = self::aclNulMessage("acl.{$side}.{$key}");
                }
            }
        }

        return $errors;
    }

    protected static function aclNulMessage(string $field): string
    {
        return "The {$field} field must not contain the NUL character (\\u0000).";
    }

    protected static function aclContainsNul(mixed $value): bool
    {
        if (is_string($value)) {
            return str_contains($value, "\0");
        }

        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if ((is_string($key) && str_contains($key, "\0")) || self::aclContainsNul($item)) {
                    return true;
                }
            }
        }

        return false;
    }
}
