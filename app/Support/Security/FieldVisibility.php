<?php

namespace App\Support\Security;

use App\Models\User;
use App\Support\Database\Dialect\DialectResolver;
use App\Support\PrincipalDTO;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/**
 * Which fields of a collection are redacted from a principal, anywhere in it.
 *
 * Field ACLs are per record, but a query is not: `?where={"salary":{"$gt":1}}` is
 * answered by the database against raw `data` before any record is serialised, so a
 * field the caller may never see still decides which rows come back, how many there
 * are, and in what order. Redacting the response afterwards does not help -- the shape
 * of the result set is the disclosure.
 *
 * So a field is queryable only if it is hidden from this principal on no record in the
 * collection. That is deliberately collection-wide rather than per record: evaluating
 * it per record would mean dropping rows from a result set, which is itself an oracle
 * and corrupts totals and pagination.
 *
 * `readonly_fields` is not consulted. It restricts writes and never conceals a value.
 */
class FieldVisibility
{
    /** @var array<string, array<int, string>> */
    protected array $memo = [];

    /**
     * Field names hidden from this principal somewhere in the collection.
     *
     * @return array<int, string>
     */
    public function hiddenInCollection(
        int $collectionId,
        ?User $user = null,
        ?PrincipalDTO $principal = null,
        ?App $app = null,
    ): array {
        // N4: a public client key bypasses nothing. Per record it is denied every field the
        // map hides from anyone (Record::getHiddenFieldsForPrincipal), so the query gate
        // has to refuse the same fields, collection-wide -- otherwise the body is redacted
        // and `?where=` / `?order=` read the value straight back.
        if ($principal !== null && $principal->isPublicKey()) {
            return $this->hiddenFromAnyone($collectionId);
        }

        // Secret keys and the master key bypass field_access entirely, as they do per record.
        if ($principal !== null && ($principal->isMasterKey || $principal->isKey())) {
            return [];
        }

        $id = match (true) {
            $principal instanceof PrincipalDTO && $principal->appUserId !== null => $principal->appUserId,
            $principal instanceof PrincipalDTO && $principal->dashboardUserId !== null => $principal->dashboardUserId,
            $user !== null => $user->id,
            default => null,
        };

        if ($id === null) {
            return [];
        }

        $typed = match (true) {
            $principal instanceof PrincipalDTO && $principal->appUserId !== null => 'app_users',
            default => 'dashboard_users',
        };

        // Roles are a dashboard concept, resolved per user per app. Record's own getters
        // merge `hidden_fields.roles` -- which is the shape the ACL docblock uses as its
        // example -- so omitting it here would redact the body and leave the query open,
        // which is the whole leak this class exists to close.
        $roleSlug = null;

        if ($typed === 'dashboard_users') {
            $resolved = $user ?? ($principal?->dashboardUserId !== null
                ? User::find($principal->dashboardUserId)
                : null);

            // A super admin is exempt per record, so exempting them here keeps the body
            // and the query gate telling the same story.
            if ($resolved?->isSuperAdmin()) {
                return [];
            }

            // Resolve the app from the collection when the caller did not pass one.
            // Leaving it optional would mean a caller that forgets it silently loses
            // role resolution and reopens the gate -- fail closed, not quietly open.
            $resolvedApp = $app ?? Collection::query()->find($collectionId)?->app;

            if ($resolved !== null && $resolvedApp !== null) {
                $roleSlug = $resolvedApp->getUserRoleSlug($resolved);
            }
        }

        // The role belongs in the key: two members of one collection differ by role.
        $memoKey = "{$collectionId}:{$typed}:{$id}:".($roleSlug ?? '-');

        if (array_key_exists($memoKey, $this->memo)) {
            return $this->memo[$memoKey];
        }

        $fields = [];

        foreach ($this->aclsWithFieldAccess($collectionId) as $raw) {
            $acl = is_string($raw) ? json_decode($raw, true) : $raw;

            if (! is_array($acl)) {
                continue;
            }

            $map = $acl['field_access']['hidden_fields'] ?? null;

            if (! is_array($map)) {
                continue;
            }

            // Mirrors Record::restrictedFieldsIn(): the typed key plus the ambiguous
            // legacy one, which applies to both id spaces (FIX-02D.1).
            $entries = [];

            foreach ([$typed, 'users'] as $space) {
                $entries[] = $map[$space][(string) $id] ?? null;
            }

            if ($roleSlug !== null) {
                $entries[] = $map['roles'][$roleSlug] ?? null;
            }

            foreach ($entries as $entry) {
                if (! is_array($entry)) {
                    continue;
                }

                foreach ($entry as $field) {
                    if (is_string($field) || is_int($field) || is_float($field)) {
                        $fields[] = (string) $field;
                    }
                }
            }
        }

        return $this->memo[$memoKey] = array_values(array_unique($fields));
    }

    /**
     * Field names hidden from anyone, on any record in the collection.
     *
     * What a public client key is denied: it cannot be told apart from any principal the
     * maps name, so every entry applies to it. See Record::everyRestrictedFieldIn().
     *
     * @return array<int, string>
     */
    protected function hiddenFromAnyone(int $collectionId): array
    {
        $memoKey = "{$collectionId}:public-key";

        if (array_key_exists($memoKey, $this->memo)) {
            return $this->memo[$memoKey];
        }

        $fields = [];

        foreach ($this->aclsWithFieldAccess($collectionId) as $raw) {
            $acl = is_string($raw) ? json_decode($raw, true) : $raw;

            if (! is_array($acl)) {
                continue;
            }

            $fields = array_merge(
                $fields,
                Record::everyRestrictedFieldIn($acl['field_access']['hidden_fields'] ?? null),
            );
        }

        return $this->memo[$memoKey] = array_values(array_unique($fields));
    }

    /**
     * The first queried field the principal cannot see, or null if none.
     *
     * @param  array<int, string>  $referenced
     * @param  array<int, string>  $hidden
     */
    public function firstHiddenFieldIn(array $referenced, array $hidden): ?string
    {
        if ($hidden === []) {
            return null;
        }

        foreach ($referenced as $field) {
            foreach ($hidden as $hiddenField) {
                // A dot path reaches into the field, so `salary.amount` is `salary`.
                if ($field === $hiddenField || str_starts_with($field, $hiddenField.'.')) {
                    return $hiddenField;
                }

                // REL-04C: and a parent contains it. Ordering or filtering by `profile`
                // while `profile.ssn` is hidden compares the whole object, ssn included,
                // and the cursor carried that object verbatim. The caller's own term is
                // named, not the hidden path beneath it.
                if (str_starts_with($hiddenField, $field.'.')) {
                    return $field;
                }
            }
        }

        return null;
    }

    /**
     * Only rows that actually carry a `hidden_fields` map, so a collection that uses no
     * field ACL costs one indexed scan returning nothing.
     *
     * A metadata read, not a membership filter (ruling Q9): the maps are unioned per
     * collection and decide which fields may be queried, never which records are returned.
     * The predicate is the dialect's (SearchSql::carriesHiddenFields). On PostgreSQL it
     * gives the same field names as the former jsonb_exists() test, which also admitted a
     * `field_access` list holding the string "hidden_fields" -- a row the loop below skips.
     *
     * @return iterable<mixed>
     */
    protected function aclsWithFieldAccess(int $collectionId): iterable
    {
        $query = Record::query()
            ->where('collection_id', $collectionId)
            ->whereNotNull('acl');

        $carries = app(DialectResolver::class)->for($query->getConnection())->search()->carriesHiddenFields('acl');

        return $query->whereRaw($carries->sql, $carries->bindings)->pluck('acl');
    }
}
