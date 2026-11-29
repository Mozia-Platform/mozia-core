<?php

namespace App\Support\Schema;

use Illuminate\Validation\ValidationException;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;

class CollectionSchemaValidator
{
    /**
     * Refusal for a new or changed non-null `on_delete` (A2). Core has no cascade or nullify
     * engine, so no rule may be added; a rule stored before 1.1.2 may be kept exactly as
     * it is (it is enforced as restrict, LegacyRelationDeleteRules) or removed.
     */
    public const ON_DELETE_UNSUPPORTED_MESSAGE = 'on_delete cannot be added or changed in this version. A delete rule stored before 1.1.2 may be sent back unchanged on the same relation field (same name and target collection), where it is enforced as restrict, or removed by sending on_delete null or leaving it out.';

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
        $storedRules = app(LegacyRelationDeleteRules::class)->ruleFields($currentCollection);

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
            // enforced. A new or changed value is refused on every field, not only
            // relations. A rule this collection already stores may be resent unchanged on
            // the same relation (same name, same target) -- so a schema read back from the
            // API saves as it is -- and is enforced as restrict; null or absent removes it.
            if (($field['on_delete'] ?? null) !== null && ! $this->keepsStoredRule($field, $name, $type, $storedRules)) {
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
     * Whether a field's non-null `on_delete` is the rule the collection already stores
     * for the same relation: same name, still a relation, same target, same value.
     *
     * @param  array<string, mixed>  $field
     * @param  array<string, array{target: string, mode: string, rule: string}>  $storedRules
     */
    protected function keepsStoredRule(array $field, string $name, string $type, array $storedRules): bool
    {
        $stored = $storedRules[$name] ?? null;
        $target = $field['target_collection'] ?? null;

        return $stored !== null
            && $type === 'relation'
            && is_string($target)
            && trim($target) === $stored['target']
            && $field['on_delete'] === $stored['rule'];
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
