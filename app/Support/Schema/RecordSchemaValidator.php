<?php

namespace App\Support\Schema;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

class RecordSchemaValidator
{
    /**
     * Validate record data against a collection schema on create.
     *
     * $nameableAppUserIds are app-user ids a relation to `app_users` may name without the
     * existence check. RelationAccessGuard passes them for an app-user principal (R4): the
     * caller, the app users the record's ACL grants, and values already on a record the
     * caller can read. Every other app-user id is refused by the guard before it gets
     * here, so the answer an app user gets never depends on whether another app user
     * exists. Empty (keys, dashboard users, the guard switched off) checks every id.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, int>  $nameableAppUserIds
     *
     * @throws ValidationException
     */
    public function validateForCreate(array $data, Collection $collection, array $nameableAppUserIds = []): void
    {
        $this->refuseNul($data);

        $schema = $collection->schema;

        if (! $schema || empty($schema['fields'] ?? [])) {
            return;
        }

        $errors = [];
        $fields = $this->indexFields($schema['fields']);
        $strict = $schema['strict'] ?? false;

        foreach ($fields as $name => $field) {
            // Present is not enough: a required field also needs a value. Without the
            // blank check, null, "" and "   " were stored as null (issue #26).
            if (($field['required'] ?? false)
                && (! array_key_exists($name, $data) || $this->isBlankValue($data[$name]))) {
                $errors["data.{$name}"][] = "The {$name} field is required.";

                continue;
            }

            if (array_key_exists($name, $data)) {
                $typeError = $this->checkType($name, $data[$name], $field['type']);
                if ($typeError) {
                    $errors["data.{$name}"][] = $typeError;
                } else {
                    $relationErrors = $this->validateRelationValue($collection, $name, $data[$name], $field, $nameableAppUserIds);
                    if ($relationErrors !== []) {
                        $errors["data.{$name}"] = array_merge($errors["data.{$name}"] ?? [], $relationErrors);
                    }
                }
            }
        }

        if ($strict) {
            foreach (array_keys($data) as $key) {
                if (! isset($fields[$key])) {
                    $errors["data.{$key}"][] = "The {$key} field is not allowed by the schema.";
                }
            }
        }

        if (! empty($errors)) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Validate record data against a collection schema on update.
     * Only validates fields present in the update payload: an update merges into the
     * stored data (PUT and PATCH alike), so an omitted required field keeps its value,
     * but a required field that is sent may not be blanked.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, int>  $nameableAppUserIds  see validateForCreate()
     *
     * @throws ValidationException
     */
    public function validateForUpdate(array $data, Collection $collection, array $nameableAppUserIds = []): void
    {
        $this->refuseNul($data);

        $schema = $collection->schema;

        if (! $schema || empty($schema['fields'] ?? [])) {
            return;
        }

        $errors = [];
        $fields = $this->indexFields($schema['fields']);
        $strict = $schema['strict'] ?? false;

        foreach ($data as $key => $value) {
            if (isset($fields[$key])) {
                if (($fields[$key]['required'] ?? false) && $this->isBlankValue($value)) {
                    $errors["data.{$key}"][] = "The {$key} field is required.";

                    continue;
                }

                $typeError = $this->checkType($key, $value, $fields[$key]['type']);
                if ($typeError) {
                    $errors["data.{$key}"][] = $typeError;
                } else {
                    $relationErrors = $this->validateRelationValue($collection, $key, $value, $fields[$key], $nameableAppUserIds);
                    if ($relationErrors !== []) {
                        $errors["data.{$key}"] = array_merge($errors["data.{$key}"] ?? [], $relationErrors);
                    }
                }
            } elseif ($strict) {
                $errors["data.{$key}"][] = "The {$key} field is not allowed by the schema.";
            }
        }

        if (! empty($errors)) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * O24 (Core 1.2.0): refuse a NUL character (U+0000) anywhere in record data -- in a
     * field name or a string value, at any depth -- on every engine, with or without a
     * schema.
     *
     * PostgreSQL's jsonb cannot store it (22P05), and the write failed as a 500. MySQL and
     * MariaDB stored it, so the same request made a record on one engine and not on another.
     * It runs before every other check, so the value never reaches a query: PostgreSQL also
     * refuses a NUL in a bound text parameter. The error names the top-level field the NUL
     * is under (`data` when it is in a top-level field name), never the value.
     *
     * @param  array<array-key, mixed>  $data
     *
     * @throws ValidationException
     */
    protected function refuseNul(array $data): void
    {
        $errors = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && str_contains($key, "\0")) {
                $errors['data'] = ['Field names must not contain the NUL character (\\u0000).'];

                continue;
            }

            if (self::containsNul($value)) {
                $errors["data.{$key}"] = ["The {$key} field must not contain the NUL character (\\u0000)."];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    protected static function containsNul(mixed $value): bool
    {
        if (is_string($value)) {
            return str_contains($value, "\0");
        }

        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if ((is_string($key) && str_contains($key, "\0")) || self::containsNul($item)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether a value counts as "no value" for a required field: null, or a string that
     * is empty after trimming. Request input reaches here already trimmed and with ""
     * turned into null by Laravel's global TrimStrings / ConvertEmptyStringsToNull, so
     * the string branch is a guard for input that was not normalised. It trims the way
     * TrimStrings does, so both agree on what blank means.
     *
     * Falsy values are values: 0, 0.0, "0", false and [] are not blank. Whether a value
     * fits the field's type (an empty JSON object decodes to [] and is not an `object`)
     * is checkType()'s question, not this one.
     */
    protected function isBlankValue(mixed $value): bool
    {
        if ($value === null) {
            return true;
        }

        return is_string($value) && Str::trim($value) === '';
    }

    /**
     * Check a single value against an expected type.
     */
    protected function checkType(string $name, mixed $value, string $type): ?string
    {
        if ($value === null) {
            return null;
        }

        $valid = match ($type) {
            'string' => is_string($value),
            'text' => is_string($value),
            'number' => is_numeric($value),
            'integer' => is_int($value),
            'boolean' => is_bool($value),
            'array' => is_array($value) && array_is_list($value),
            'object' => is_array($value) && ! array_is_list($value),
            'date' => is_string($value) && strtotime($value) !== false,
            'relation' => $this->isValidRelationValue($value),
            default => true,
        };

        if (! $valid) {
            return "The {$name} field must be of type {$type}.";
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<int, int>  $nameableAppUserIds
     * @return array<int, string>
     */
    protected function validateRelationValue(Collection $collection, string $name, mixed $value, array $field, array $nameableAppUserIds = []): array
    {
        if (($field['type'] ?? null) !== 'relation' || $value === null) {
            return [];
        }

        $targetCollectionName = $field['target_collection'] ?? null;
        $mode = $field['mode'] ?? 'one';

        if (! is_string($targetCollectionName) || $targetCollectionName === '') {
            return ["The {$name} relation is missing a target collection."];
        }

        if ($targetCollectionName === 'app_users') {
            $relationIds = $mode === 'many'
                ? collect(is_array($value) ? $value : [])
                : collect([$value]);

            $normalizedIds = $relationIds
                ->filter(fn (mixed $relationId): bool => is_numeric($relationId) && (int) $relationId > 0)
                ->map(fn (mixed $relationId): int => (int) $relationId)
                ->unique()
                ->values();

            if ($normalizedIds->isEmpty() && $relationIds->isNotEmpty()) {
                return ["The {$name} relation must reference valid app user ids."];
            }

            // R4: ids the caller may name are not looked up, so whether they exist
            // never shows in the answer (see validateForCreate()).
            $checkedIds = $normalizedIds
                ->reject(fn (int $relationId): bool => in_array($relationId, $nameableAppUserIds, true))
                ->values();

            if ($checkedIds->isEmpty()) {
                return [];
            }

            $existingCount = AppUser::query()
                ->where('app_id', $collection->app_id)
                ->whereIn('id', $checkedIds->all())
                ->count();

            if ($existingCount !== $checkedIds->count()) {
                return ["The {$name} relation references missing app users."];
            }

            return [];
        }

        $targetCollection = Collection::query()
            ->where('app_id', $collection->app_id)
            ->where('name', $targetCollectionName)
            ->first();

        if (! $targetCollection) {
            return ["The {$name} relation target {$targetCollectionName} does not exist."];
        }

        $relationIds = $mode === 'many'
            ? collect(is_array($value) ? $value : [])
            : collect([$value]);

        $normalizedIds = $relationIds
            ->filter(fn (mixed $relationId): bool => is_numeric($relationId) && (int) $relationId > 0)
            ->map(fn (mixed $relationId): int => (int) $relationId)
            ->unique()
            ->values();

        if ($normalizedIds->isEmpty() && $relationIds->isNotEmpty()) {
            return ["The {$name} relation must reference valid record ids."];
        }

        if ($normalizedIds->isEmpty()) {
            return [];
        }

        $existingCount = Record::query()
            ->where('app_id', $collection->app_id)
            ->where('collection_id', $targetCollection->id)
            ->whereIn('id', $normalizedIds->all())
            ->count();

        if ($existingCount !== $normalizedIds->count()) {
            return ["The {$name} relation references missing records in {$targetCollectionName}."];
        }

        return [];
    }

    protected function isValidRelationValue(mixed $value): bool
    {
        if (is_numeric($value) && (int) $value > 0) {
            return true;
        }

        if (! is_array($value)) {
            return false;
        }

        foreach ($value as $relationId) {
            if (! is_numeric($relationId) || (int) $relationId <= 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Index schema fields by name for fast lookup.
     *
     * @param  array<int, array{name: string, type: string, required?: bool}>  $fields
     * @return array<string, array{name: string, type: string, required?: bool}>
     */
    protected function indexFields(array $fields): array
    {
        $indexed = [];
        foreach ($fields as $field) {
            if (isset($field['name'])) {
                $indexed[$field['name']] = $field;
            }
        }

        return $indexed;
    }
}
