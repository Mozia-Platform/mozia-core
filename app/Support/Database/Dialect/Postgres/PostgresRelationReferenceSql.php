<?php

namespace App\Support\Database\Dialect\Postgres;

use App\Support\Database\Dialect\Contracts\RelationReferenceSql;
use App\Support\Database\Dialect\SqlFragment;
use App\Support\Schema\LegacyRelationDeleteRules;

/**
 * The A2 reference check on PostgreSQL, moved from LegacyRelationDeleteRules unchanged
 * (DB-8): the same SQL text and the same bindings, in the same order.
 *
 * The field's value is read as a jsonb array (a scalar is wrapped), and each element
 * yields `ids.n`: a JSON number truncated, a string matching NUMERIC_STRING_PATTERN cast
 * and truncated, anything else NULL.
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
     * a value that names none). Bindings: the field name three times, then the pattern.
     */
    protected function referencedIds(string $data): string
    {
        $value = $data.' -> CAST(? AS text)';

        return "FROM jsonb_array_elements(CASE WHEN jsonb_typeof({$value}) = 'array' THEN {$value} ELSE jsonb_build_array({$value}) END) AS rel(e) "
            .'CROSS JOIN LATERAL (SELECT CASE jsonb_typeof(rel.e) '
            ."WHEN 'number' THEN trunc(CAST(rel.e #>> '{}' AS numeric)) "
            ."WHEN 'string' THEN CASE WHEN (rel.e #>> '{}') ~ CAST(? AS text) THEN trunc(CAST(rel.e #>> '{}' AS numeric)) END "
            .'END AS n) AS ids';
    }

    /**
     * @return array<int, string>
     */
    protected function bindings(string $field): array
    {
        return [$field, $field, $field, LegacyRelationDeleteRules::NUMERIC_STRING_PATTERN];
    }
}
