<?php

namespace App\Support\Database\Dialect\Postgres;

use App\Support\Database\Dialect\Contracts\SearchSql;
use App\Support\Database\Dialect\HiddenFieldSubject;
use App\Support\Database\Dialect\SqlFragment;

/**
 * Search on PostgreSQL, where records.data and records.acl are jsonb.
 *
 * [PG-CHANGE D1] (PGC-1): up to 1.1 a record matched when the term was a substring of
 * `data::text` with the hidden keys removed, so numbers, booleans, nested key names, JSON
 * punctuation and the junction between two fields all matched. Now only the visible
 * top-level key names and the JSON strings under them do, as on the MySQL family.
 *
 * The hidden-entry sources and the poisoning rule are the A1 SQL, moved from SearchService
 * unchanged. Every operation on stored values is total over jsonb: `->` on the wrong type
 * yields NULL, jsonb_path_query runs silent, nothing casts a stored value, and jsonb_each
 * runs only over an object -- so no stored ACL or data shape can raise.
 */
class PostgresSearchSql implements SearchSql
{
    public function carriesHiddenFields(string $acl): SqlFragment
    {
        return new SqlFragment("({$acl}->'field_access'->'hidden_fields') IS NOT NULL");
    }

    public function visibleTermMatch(string $data, string $acl, string $term, ?HiddenFieldSubject $subject): SqlFragment
    {
        $pattern = self::likePattern($term);
        $open = $this->fieldsMatch($data, null, $pattern);

        if ($subject === null) {
            return $open;
        }

        [$entries, $entryBindings] = $this->hiddenEntries($acl, $subject);
        $redactedMatch = $this->fieldsMatch($data, 'h.names', $pattern);

        // i.e: one JSON value naming a hidden field. PHP casts strings and integers to the
        // name; anything else is either ignored by the model (filtered out in the typed
        // sources) or poisons the row. A dotted name hides its top-level key too.
        $nameable = "(jsonb_typeof(i.e) = 'string' OR (jsonb_typeof(i.e) = 'number' AND (i.e #>> '{}') ~ '^-{0,1}[0-9]{1,18}$'))";

        $redacted = 'COALESCE((SELECT CASE WHEN h.poisoned THEN false ELSE '.$redactedMatch->sql.' END FROM ('
            ."SELECT bool_or(NOT {$nameable}) AS poisoned,"
            ." COALESCE(array_agg(i.e #>> '{}') || array_agg(split_part(i.e #>> '{}', '.', 1)), '{}'::text[]) AS names"
            ." FROM ({$entries}) AS i(e)) AS h), false)";

        return new SqlFragment(
            '(CASE WHEN '.$this->carriesHiddenFields($acl)->sql." THEN {$redacted} ELSE {$open->sql} END)",
            [...$redactedMatch->bindings, ...$entryBindings, ...$open->bindings],
        );
    }

    /**
     * A top-level key of $data, not among $names (a text[] expression; null: none), whose
     * name or one of whose JSON strings at any depth contains the pattern, case folded.
     * Level 0 is tested on its own, so nothing depends on whether `.**` includes it.
     */
    protected function fieldsMatch(string $data, ?string $names, string $pattern): SqlFragment
    {
        $like = "LIKE {$this->fold('?::text')} ESCAPE '!'";
        $visible = $names === null ? '' : "f.k <> ALL ({$names}) AND ";

        return new SqlFragment(
            "EXISTS (SELECT 1 FROM jsonb_each(CASE WHEN jsonb_typeof({$data}) = 'object' THEN {$data} ELSE '{}'::jsonb END) AS f(k, v)"
            ." WHERE {$visible}({$this->fold('f.k')} {$like}"
            ." OR (jsonb_typeof(f.v) = 'string' AND {$this->fold("f.v #>> '{}'")} {$like})"
            ." OR EXISTS (SELECT 1 FROM jsonb_path_query(f.v, 'strict \$.**{1 to last}', '{}', true) AS s(x)"
            ." WHERE jsonb_typeof(s.x) = 'string' AND {$this->fold("s.x #>> '{}'")} {$like})))",
            [$pattern, $pattern, $pattern],
        );
    }

    /**
     * Case folding: lower() under the database's LC_CTYPE (contract 4.4). Ruling Q2 pins
     * `COLLATE "und-x-icu"` here once PRB-24 shows it on the CI and PGDG images; until
     * then deployment-check warns about a C/POSIX ctype (PGC-7).
     */
    protected function fold(string $expression): string
    {
        return "lower({$expression})";
    }

    /**
     * The JSON values that name a field hidden from $subject on one row, as one SELECT of a
     * single jsonb column, with its bindings. Mirrors Record::getHiddenFieldsForPrincipal():
     *
     *   public key (N4)    every name under every entry: everyRestrictedFieldIn()
     *   dashboard member   `dashboard_users` and legacy `users` entries for the user's id, and
     *                      `roles` for the user's role slug (getHiddenFieldsForUser())
     *   app user           `app_users` and legacy `users` entries for its id
     *                      (restrictedFieldsIn())
     *
     * An entry is read as PHP reads it: `$map[$space]["5"]` finds the key "5" of an object
     * AND element 5 of a list, so both spellings are taken. `.**{1}` yields the direct
     * children of an object or an array alike -- the values `array_merge` and `foreach`
     * see -- and nothing for a scalar, as is_array() rejects it.
     *
     * @return array{0: string, 1: array<int, int|string>}
     */
    protected function hiddenEntries(string $acl, HiddenFieldSubject $subject): array
    {
        $map = "{$acl}->'field_access'->'hidden_fields'";

        if ($subject->kind === HiddenFieldSubject::PUBLIC_KEY) {
            // Level 3 under the map: map -> space -> subject -> name, over objects and
            // lists alike, which is everyRestrictedFieldIn()'s three foreach loops.
            return [
                "SELECT e FROM jsonb_path_query(COALESCE({$map}, 'null'::jsonb), 'strict \$.**{3}', '{}', true) AS t(e)"
                ." WHERE jsonb_typeof(e) IN ('string', 'number')",
                [],
            ];
        }

        if ($subject->kind === HiddenFieldSubject::APP_USER) {
            return $this->restrictedEntries($map, 'app_users', $subject->id);
        }

        [$sql, $bindings] = $this->restrictedEntries($map, 'dashboard_users', $subject->id);

        // getHiddenFieldsForUser() merges the role's entry raw -- no type filter -- so
        // every child is kept, and anything that is not a name poisons the row.
        $slug = $subject->roleSlug;

        if ($slug !== null) {
            $sql .= ' UNION ALL '.$this->children("{$map}->'roles'->(?::text)", typed: false);
            $bindings[] = $slug;

            if (preg_match('/^(0|[1-9][0-9]{0,8})$/', $slug) === 1) {
                $sql .= ' UNION ALL '.$this->children("{$map}->'roles'->(?::int)", typed: false);
                $bindings[] = (int) $slug;
            }
        }

        return [$sql, $bindings];
    }

    /**
     * Record::restrictedFieldsIn($map, $typedKey, $id): the typed space and the ambiguous
     * legacy `users` one, each as an object key and as a list index; only string and
     * number children, as the model filters them.
     *
     * @return array{0: string, 1: array<int, int|string>}
     */
    protected function restrictedEntries(string $map, string $typedKey, int $id): array
    {
        $sql = [];
        $bindings = [];

        foreach ([$typedKey, 'users'] as $space) {
            $sql[] = $this->children("{$map}->'{$space}'->(?::text)", typed: true);
            $bindings[] = (string) $id;

            // No JSON list is that long, and the cast would overflow.
            if ($id <= 2147483647) {
                $sql[] = $this->children("{$map}->'{$space}'->(?::int)", typed: true);
                $bindings[] = $id;
            }
        }

        return [implode(' UNION ALL ', $sql), $bindings];
    }

    protected function children(string $entry, bool $typed): string
    {
        return "SELECT e FROM jsonb_path_query(COALESCE({$entry}, 'null'::jsonb), 'strict \$.**{1}', '{}', true) AS t(e)"
            .($typed ? " WHERE jsonb_typeof(e) IN ('string', 'number')" : '');
    }

    /**
     * The term as a literal LIKE pattern. `!` is the escape character rather than a
     * backslash because a backslash in an ESCAPE literal is itself an escape on MySQL.
     */
    public static function likePattern(string $term): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';
    }
}
