<?php

namespace App\Support\Schema;

use Illuminate\Validation\ValidationException;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

class RecordSchemaValidator
{
    /**
     * Validate record data against a collection schema on create.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    public function validateForCreate(array $data, Collection $collection): void
    {
        $schema = $collection->schema;

        if (! $schema || empty($schema['fields'] ?? [])) {
            return;
        }

        $errors = [];
        $fields = $this->indexFields($schema['fields']);
        $strict = $schema['strict'] ?? false;

        foreach ($fields as $name => $field) {
            if (($field['required'] ?? false) && ! array_key_exists($name, $data)) {
                $errors["data.{$name}"][] = "The {$name} field is required.";

                continue;
            }

            if (array_key_exists($name, $data)) {
                $typeError = $this->checkType($name, $data[$name], $field['type']);
                if ($typeError) {
                    $errors["data.{$name}"][] = $typeError;
                } else {
                    $relationErrors = $this->validateRelationValue($collection, $name, $data[$name], $field);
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
     * Only validates fields present in the update payload.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    public function validateForUpdate(array $data, Collection $collection): void
    {
        $schema = $collection->schema;

        if (! $schema || empty($schema['fields'] ?? [])) {
            return;
        }

        $errors = [];
        $fields = $this->indexFields($schema['fields']);
        $strict = $schema['strict'] ?? false;

        foreach ($data as $key => $value) {
            if (isset($fields[$key])) {
                $typeError = $this->checkType($key, $value, $fields[$key]['type']);
                if ($typeError) {
                    $errors["data.{$key}"][] = $typeError;
                } else {
                    $relationErrors = $this->validateRelationValue($collection, $key, $value, $fields[$key]);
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
     * @return array<int, string>
     */
    protected function validateRelationValue(Collection $collection, string $name, mixed $value, array $field): array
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

            if ($normalizedIds->isEmpty()) {
                return [];
            }

            $existingCount = AppUser::query()
                ->where('app_id', $collection->app_id)
                ->whereIn('id', $normalizedIds->all())
                ->count();

            if ($existingCount !== $normalizedIds->count()) {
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
