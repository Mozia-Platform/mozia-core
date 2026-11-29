<?php

namespace App\Support\Database\Dialect\MySql;

use App\Support\Database\Dialect\Contracts\RelationReferenceSql;
use App\Support\Database\Dialect\SqlFragment;
use App\Support\Schema\LegacyRelationDeleteRules;

/**
 * The A2 reference check on MySQL 8.4 and MariaDB 10.11 / 11.4 (DB-8, inventory A1/5.3).
 *
 * The field's value v = JSON_EXTRACT(data, '$."field"') names an id through:
 * - v itself, when it is a scalar; or
 * - each element of v, when it is an array, read through JSON_TABLE's ordinality and
 *   extracted again, so every element keeps its JSON type on both engines (MariaDB's
 *   JSON_TABLE columns would otherwise turn "5" and 5 into the same text).
 *
 * An element e names n(e):
 * - a JSON number: TRUNCATE(CAST(JSON_UNQUOTE(e) AS DECIMAL(65,30)), 0);
 * - a JSON string matching NUMERIC_STRING_PATTERN: the same cast of its trimmed text;
 * - anything else (object, array, boolean, null, other strings): NULL.
 * DECIMAL(65,30) holds 35 integer digits, so every record id compares exactly; a larger
 * value (`1e9999`) saturates and names no record, as PHP's (int) cast names none either.
 *
 * The pattern is NUMERIC_STRING_PATTERN with `\s` spelled as PHP's is_numeric() whitespace,
 * `[ \t\n\r\x0B\f]`: MySQL's ICU and MariaDB's PCRE2 would read `\s` as Unicode whitespace,
 * which the cast does not accept.
 *
 * The field name goes in as a bound JSON path with the member quoted, so a name with dots,
 * spaces, quotes or leading digits reads that one key.
 */
class MySqlFamilyRelationReferenceSql implements RelationReferenceSql
{
    public function referencesId(string $data, string $field, int $id): SqlFragment
    {
        return $this->names($data, $field, new SqlFragment('= ?', [$id]));
    }

    public function referencesLiveRecordIn(string $data, string $field, int $appId, int $collectionId): SqlFragment
    {
        return $this->names($data, $field, new SqlFragment(
            'IN (SELECT t.id FROM records AS t WHERE t.app_id = ? AND t.collection_id = ? AND t.deleted_at IS NULL)',
            [$appId, $collectionId],
        ));
    }

    /**
     * NUMERIC_STRING_PATTERN as the MySQL family's REGEXP reads it.
     */
    public static function numericStringPattern(): string
    {
        return str_replace('\s', '[ \t\n\r\x0B\f]', LegacyRelationDeleteRules::NUMERIC_STRING_PATTERN);
    }

    /**
     * The JSON path of one top-level member, quoted: `$."name"`.
     */
    public static function memberPath(string $field): string
    {
        return '$.'.json_encode($field, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * `(n(v) <test> OR EXISTS (SELECT 1 FROM JSON_TABLE(<v if an array>) ... WHERE n(v[i]) <test>))`
     */
    protected function names(string $data, string $field, SqlFragment $test): SqlFragment
    {
        $value = new SqlFragment("JSON_EXTRACT({$data}, ?)", [self::memberPath($field)]);
        $element = new SqlFragment("JSON_EXTRACT({$value->sql}, CONCAT('\$[', g.i - 1, ']'))", $value->bindings);
        $scalar = $this->number($value);
        $listed = $this->number($element);

        return new SqlFragment(
            "({$scalar->sql} {$test->sql} OR EXISTS (SELECT 1 FROM JSON_TABLE("
            ."CASE WHEN JSON_TYPE({$value->sql}) = 'ARRAY' THEN {$value->sql} ELSE '[]' END, "
            ."'\$[*]' COLUMNS (i FOR ORDINALITY)) AS g WHERE {$listed->sql} {$test->sql}))",
            [
                ...$scalar->bindings, ...$test->bindings,
                ...$value->bindings, ...$value->bindings,
                ...$listed->bindings, ...$test->bindings,
            ],
        );
    }

    /**
     * n(e): the id a JSON value names, or NULL.
     */
    protected function number(SqlFragment $e): SqlFragment
    {
        return new SqlFragment(
            "CASE WHEN JSON_TYPE({$e->sql}) IN ('INTEGER', 'UNSIGNED INTEGER', 'DOUBLE', 'DECIMAL') "
            ."THEN TRUNCATE(CAST(JSON_UNQUOTE({$e->sql}) AS DECIMAL(65,30)), 0) "
            ."WHEN JSON_TYPE({$e->sql}) = 'STRING' AND JSON_UNQUOTE({$e->sql}) REGEXP ? "
            ."THEN TRUNCATE(CAST(TRIM(JSON_UNQUOTE({$e->sql})) AS DECIMAL(65,30)), 0) END",
            [
                ...$e->bindings, ...$e->bindings, ...$e->bindings, ...$e->bindings,
                self::numericStringPattern(),
                ...$e->bindings,
            ],
        );
    }
}
