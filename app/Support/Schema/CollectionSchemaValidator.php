<?php

namespace App\Support\Schema;

use Illuminate\Validation\ValidationException;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;

class CollectionSchemaValidator
{
    /**
     * Refusal for any non-null `on_delete`. Relations are plain stored ids: deleting a
     * target record neither restricts, nullifies nor cascades to the records that point
     * at it, so a schema may not declare that it does.
     */
    public const ON_DELETE_UNSUPPORTED_MESSAGE = 'on_delete is not supported in this version: relations are not enforced when a target record is deleted. Remove on_delete or set it to null.';

    /**
     * @param  array<string, mixed>|null  $schema
     *
     * @throws ValidationException
     */
    public function validate(?array $schema, App $app, ?Collection $currentCollection = null): void
    {
        if (! $schema || ! is_array($schema['fields'] ?? null)) {
            return;
        }

        $errors = [];
        $names = [];

        foreach ($schema['fields'] as $index => $field) {
            if (! is_array($field)) {
                $errors["schema.fields.{$index}"][] = 'Each schema field must be an object.';

                continue;
            }

            $name = trim((string) ($field['name'] ?? ''));
            $type = (string) ($field['type'] ?? '');

            if ($name === '') {
                $errors["schema.fields.{$index}.name"][] = 'Field name is required.';
            } elseif (isset($names[$name])) {
                $errors["schema.fields.{$index}.name"][] = "The {$name} field is defined more than once.";
            } else {
                $names[$name] = true;
            }

            if (! in_array($type, $this->allowedTypes(), true)) {
                $errors["schema.fields.{$index}.type"][] = "The {$type} field type is not supported.";
            }

            // 1.1.2 (A2): restrict, nullify and cascade were accepted and stored but never
            // enforced. Refused on every field, not only relations, so no schema can claim
            // a delete behaviour Core does not have. Stored values are left in place and
            // are not returned by CollectionResource.
            if (($field['on_delete'] ?? null) !== null) {
                $errors["schema.fields.{$index}.on_delete"][] = self::ON_DELETE_UNSUPPORTED_MESSAGE;
            }

            if ($type !== 'relation') {
                continue;
            }

            $targetCollection = trim((string) ($field['target_collection'] ?? ''));
            $mode = (string) ($field['mode'] ?? '');

            if ($targetCollection === '') {
                $errors["schema.fields.{$index}.target_collection"][] = 'Relation fields require a target collection.';
            } else {
                $targetExists = $this->isBuiltInRelationTarget($targetCollection) || Collection::query()
                    ->where('app_id', $app->id)
                    ->where('name', $targetCollection)
                    ->when(
                        $currentCollection !== null,
                        fn ($query) => $query->whereKeyNot($currentCollection->id),
                    )
                    ->exists();

                $isCurrentCollection = $currentCollection?->name === $targetCollection;

                if (! $targetExists && ! $isCurrentCollection) {
                    $errors["schema.fields.{$index}.target_collection"][] = "The target collection {$targetCollection} does not exist in this app.";
                }
            }

            if (! in_array($mode, ['one', 'many'], true)) {
                $errors["schema.fields.{$index}.mode"][] = 'Relation mode must be one or many.';
            }
        }

        if (! empty($errors)) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @return array<int, string>
     */
    protected function allowedTypes(): array
    {
        return [
            'string',
            'text',
            'number',
            'integer',
            'boolean',
            'array',
            'object',
            'date',
            'relation',
        ];
    }

    protected function isBuiltInRelationTarget(string $targetCollection): bool
    {
        return in_array($targetCollection, ['app_users'], true);
    }
}
