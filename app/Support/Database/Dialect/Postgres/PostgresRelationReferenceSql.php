<?php

namespace App\Support\Database\Dialect\Postgres;

use App\Support\Database\Dialect\Contracts\RelationReferenceSql;
use App\Support\Database\Dialect\SqlFragment;
use App\Support\Schema\LegacyRelationDeleteRules;

/**
 * The A2 reference check on PostgreSQL. Moved from LegacyRelationDeleteRules in DB-8, then
 * changed on purpose:
 * - [PG-CHANGE PGC-11] an object whose keys are exactly "0".."n-1", in any order, is read
 *   as the list it represents (its values), as PHP decodes it; any other object names
 *   nothing, as before;
 * - [PG-CHANGE PGC-12] the numeric-string pattern spells whitespace as PHP's is_numeric()
 *   does (LegacyRelationDeleteRules::NUMERIC_STRING_PATTERN), so a Unicode space no longer
 *   matches and then fails the numeric cast (22P02, a 500); and that same whitespace is
 *   stripped before the cast on every engine (DB-8b), rather than left to the cast.
 *
 * The field's value is read once (`src.j`) and turned into a jsonb array: an array as it
 * is, an index-keyed object as its values, anything else wrapped. Each element yields
 * `ids.n`: a JSON number truncated, a string matching the pattern cast and truncated,
 * anything else NULL. Every branch that could fail on the wrong JSON type (the key scan,
 * the key cast) sits behind a CASE that has already checked the type, since PostgreSQL
 * does not order AND operands.
 */
class PostgresRelationReferenceSql implements RelationReferenceSql
{
    public function referencesId(string $data, string $field, int $id): SqlFragment
    {
        return new SqlFragment(
            'EXISTS (SELECT 1 '.$this->referencedIds($data).' WHERE ids.n = CAST(? AS numeric))',
            [...$this->bindings($field), $id],
        );
    }

    public function referencesLiveRecordIn(string $data, string $field, int $appId, int $collectionId): SqlFragment
    {
        // ids.n is numeric and may exceed bigint; the CASE keeps the cast from ever
        // seeing a value out of range (PostgreSQL does not order AND operands).
        return new SqlFragment(
            'EXISTS (SELECT 1 '.$this->referencedIds($data).' WHERE EXISTS ('
            .'SELECT 1 FROM records AS t WHERE t.app_id = ? AND t.collection_id = ? AND t.deleted_at IS NULL '
            .'AND t.id = CASE WHEN ids.n >= 1 AND ids.n <= 9223372036854775807 THEN CAST(ids.n AS bigint) END))',
            [...$this->bindings($field), $appId, $collectionId],
        );
    }

    /**
     * FROM clause yielding one row per id the field names, as `ids.n` (numeric, NULL for
     * a value that names none). Bindings: the field name, the match pattern, then the
     * whitespace to strip before the cast.
     */
    protected function referencedIds(string $data): string
    {
        $indexKeyed = 'NOT EXISTS (SELECT 1 FROM jsonb_object_keys(src.j) AS k(name) WHERE NOT CASE '
            ."WHEN k.name ~ '^(0|[1-9][0-9]{0,8})\$' THEN CAST(k.name AS integer) < (SELECT count(*) FROM jsonb_object_keys(src.j)) "
            .'ELSE false END)';

        return "FROM (SELECT {$data} -> CAST(? AS text) AS j) AS src "
            .'CROSS JOIN LATERAL jsonb_array_elements(CASE jsonb_typeof(src.j) '
            ."WHEN 'array' THEN src.j "
            ."WHEN 'object' THEN CASE WHEN {$indexKeyed} THEN (SELECT jsonb_agg(o.value) FROM jsonb_each(src.j) AS o) ELSE jsonb_build_array(src.j) END "
            .'ELSE jsonb_build_array(src.j) END) AS rel(e) '
            .'CROSS JOIN LATERAL (SELECT CASE jsonb_typeof(rel.e) '
            ."WHEN 'number' THEN trunc(CAST(rel.e #>> '{}' AS numeric)) "
            ."WHEN 'string' THEN CASE WHEN (rel.e #>> '{}') ~ CAST(? AS text) "
            ."THEN trunc(CAST(regexp_replace(rel.e #>> '{}', CAST(? AS text), '', 'g') AS numeric)) END "
            .'END AS n) AS ids';
    }

    /**
     * @return array<int, string>
     */
    protected function bindings(string $field): array
    {
        return [$field, LegacyRelationDeleteRules::NUMERIC_STRING_PATTERN, LegacyRelationDeleteRules::NUMERIC_STRING_TRIM_PATTERN];
    }
}
