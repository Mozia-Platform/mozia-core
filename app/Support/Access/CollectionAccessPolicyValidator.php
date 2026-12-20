<?php

namespace App\Support\Access;

use Illuminate\Validation\ValidationException;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;

/**
 * ADR 0001 §2.1 — save-time structural validation of a collection's access_policy, plus resolution of
 * the parent collection name to an id (enforcement always uses the id; a rename must never re-point
 * children). Throws a 422 on `access_policy` for anything malformed, so a bad policy can never be
 * stored; the runtime CollectionAccessPolicy::fromStored is the second, fail-closed line.
 *
 * Returns the NORMALISED policy to store (with parent.collection_id filled), or null for a null input.
 */
final class CollectionAccessPolicyValidator
{
    /**
     * @param  array<string, mixed>|null  $schema  the child collection's own schema (fields)
     * @param  array<string, mixed>|null  $policy  the submitted access_policy
     * @return array<string, mixed>|null
     *
     * @throws ValidationException
     */
    public function validate(App $app, ?array $schema, ?array $policy, ?int $selfCollectionId = null): ?array
    {
        if ($policy === null) {
            return null;
        }

        $fail = fn (string $msg) => throw ValidationException::withMessages(['access_policy' => [$msg]]);

        if (($policy['version'] ?? null) !== 1) {
            $fail('access_policy.version must be 1.');
        }
        foreach (array_keys($policy) as $k) {
            if (! in_array($k, ['version', 'parent', 'author', 'manage'], true)) {
                $fail("Unknown access_policy key: {$k}.");
            }
        }

        $fields = [];
        foreach (($schema['fields'] ?? []) as $f) {
            if (is_array($f) && isset($f['name'])) {
                $fields[$f['name']] = $f;
            }
        }

        $normalized = ['version' => 1];

        if (array_key_exists('parent', $policy)) {
            $p = $policy['parent'];
            if (! is_array($p)) {
                $fail('access_policy.parent must be an object.');
            }
            foreach (array_keys($p) as $k) {
                if (! in_array($k, ['field', 'collection_id', 'create_child', 'child_read_acl'], true)) {
                    $fail("Unknown access_policy.parent key: {$k}.");
                }
            }
            $field = $p['field'] ?? null;
            if (! is_string($field) || ! isset($fields[$field])) {
                $fail('access_policy.parent.field must name a field in this collection.');
            }
            $def = $fields[$field];
            if (($def['type'] ?? null) !== 'relation' || ($def['mode'] ?? 'one') !== 'one' || ($def['required'] ?? false) !== true) {
                $fail("access_policy.parent.field '{$field}' must be a required relation with mode 'one'.");
            }
            $onDelete = $def['on_delete'] ?? 'restrict';
            if (! in_array($onDelete, ['restrict', 'cascade'], true)) {
                $fail("access_policy.parent.field '{$field}' must have on_delete restrict or cascade (nullify is refused for inheritance).");
            }
            $targetName = $def['target_collection'] ?? null;
            if (! is_string($targetName) || $targetName === 'app_users') {
                $fail('access_policy.parent.field must target a record collection (not app_users).');
            }
            $target = Collection::query()->where('app_id', $app->id)->where('name', $targetName)->first();
            if ($target === null) {
                $fail("access_policy parent collection '{$targetName}' does not exist in this app.");
            }
            if ($selfCollectionId !== null && $target->id === $selfCollectionId) {
                $fail('A collection cannot be its own parent.');
            }
            // Exactly one level: the parent must not itself inherit.
            if ($target->accessPolicy()->hasParent()) {
                $fail("access_policy parent collection '{$targetName}' already inherits; only one level is allowed.");
            }

            $createChild = $p['create_child'] ?? 'read';
            if (! in_array($createChild, ['read', 'write', 'acl'], true)) {
                $fail('access_policy.parent.create_child must be read, write or acl.');
            }
            $childReadAcl = $p['child_read_acl'] ?? 'reject';
            if (! in_array($childReadAcl, ['reject', 'narrow'], true)) {
                $fail('access_policy.parent.child_read_acl must be reject or narrow.');
            }

            $normalized['parent'] = [
                'field' => $field,
                'collection_id' => $target->id,
                'create_child' => $createChild,
                'child_read_acl' => $childReadAcl,
            ];
        }

        if (array_key_exists('author', $policy)) {
            $a = $policy['author'];
            if (! is_array($a)) {
                $fail('access_policy.author must be an object.');
            }
            foreach (array_keys($a) as $k) {
                if (! in_array($k, ['expose', 'field'], true)) {
                    $fail("Unknown access_policy.author key: {$k}.");
                }
            }
            $expose = $a['expose'] ?? false;
            if (! is_bool($expose)) {
                $fail('access_policy.author.expose must be a boolean.');
            }
            $authorField = null;
            if (array_key_exists('field', $a)) {
                $authorField = $a['field'];
                if (! is_string($authorField) || ! isset($fields[$authorField])) {
                    $fail('access_policy.author.field must name a field in this collection.');
                }
                $def = $fields[$authorField];
                if (($def['type'] ?? null) !== 'relation' || ($def['target_collection'] ?? null) !== 'app_users') {
                    $fail("access_policy.author.field '{$authorField}' must be a relation to app_users.");
                }
            }
            $normalized['author'] = array_filter([
                'expose' => $expose,
                'field' => $authorField,
            ], fn ($v) => $v !== null);
            $normalized['author']['expose'] = $expose;
        }

        if (array_key_exists('manage', $policy)) {
            $manage = $policy['manage'];
            // `creator_and_acl` delegated membership management (ADR §2.3) is not yet implemented.
            // Reject it at save time rather than store a mode that silently does nothing (a footgun:
            // membership would stay creator-only regardless). The runtime value object still tolerates
            // it and fails safe to creator, but the API must not let an operator configure it.
            if ($manage !== 'creator') {
                $fail("access_policy.manage must be 'creator' (creator_and_acl delegation is not yet supported).");
            }
            $normalized['manage'] = $manage;
        }

        // Fail closed on a policy that would parse to deny.
        if (CollectionAccessPolicy::fromStored($normalized)->isDeny()) {
            $fail('access_policy is invalid.');
        }

        return $normalized;
    }
}
