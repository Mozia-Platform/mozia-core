<?php

namespace App\Support\Database\Dialect\MySql;

use App\Support\Database\Dialect\Contracts\RelationReferenceSql;
use App\Support\Database\Dialect\SqlFragment;
use App\Support\Schema\LegacyRelationDeleteRules;

/**
 * The A2 reference check on MySQL 8.4 and MariaDB 10.11 / 11.4 (DB-8, inventory A1/5.3).
 *
 * The field's value v = JSON_EXTRACT(data, '$."field"') names an id through:
 * - v itself, when it is a scalar;
 * - each element of v, when it is an array, read through JSON_TABLE's ordinality and
 *   extracted again, so every element keeps its JSON type on both engines (MariaDB's
 *   JSON_TABLE columns would otherwise turn "5" and 5 into the same text);
 * - each value of v, when it is an object whose keys are exactly "0".."n-1" in any order
 *   (PGC-11): the list such an object represents. Its keys are not read as text: v has
 *   n keys, and "0".."n-1" are all present, so they are all its keys. Any other object
 *   names nothing.
 *
 * An element e names n(e):
 * - a JSON number: its text, truncated to an integer (truncatedId(): DECIMAL(65,30), or
 *   DOUBLE first when the text has an exponent);
 * - a JSON string matching NUMERIC_STRING_PATTERN: the same cast of its text, with the
 *   pattern's whitespace stripped first (REGEXP_REPLACE; TRIM would remove spaces only);
 * - anything else (object, array, boolean, null, other strings): NULL.
 * DECIMAL(65,30) holds 35 integer digits, so every record id compares exactly; a larger
 * value (`1e9999`) saturates and names no record, as PHP's (int) cast names none either.
 * The pattern spells whitespace as PHP's is_numeric() does (PGC-12): MySQL's ICU and
 * MariaDB's PCRE2 would read `\s` as Unicode whitespace, which the cast does not accept.
 * It ends with `\z` (numericStringPattern()). Every JSON_TABLE gets a document that is
 * never NULL: the array, the object's keys, or JSON_ARRAY().
 *
 * Collation (contract 4.12, probe run 173 C1): JSON_TYPE and JSON_UNQUOTE return
 * utf8mb4_bin text, and literals and parameters take the connection collation, so the two
 * never meet bare. A compared type name is form B (`CAST(JSON_TYPE(..) AS BINARY)`); a
 * REGEXP or REGEXP_REPLACE subject is form T (`CONVERT(.. USING utf8mb4) COLLATE
 * utf8mb4_bin`, never binary: ICU refuses it, PCRE2 would match bytes); a JSON_TABLE
 * document constant is form J (`JSON_ARRAY()`, not '[]'). Numeric casts need nothing.
 *
 * The field name goes in as a bound JSON path with the member quoted, so a name with dots,
 * spaces, quotes or leading digits reads that one key. The SQL is assembled by compose(),
 * which collects each part's bindings in the order the part appears.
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
     * NUMERIC_STRING_PATTERN as the MySQL family reads it: the same whitespace (PGC-12),
     * ended by `\z` instead of `$`. ICU's `$` (MySQL) also matches before a final U+0085,
     * U+2028 or U+2029, so "5" followed by one of them would count as a reference although
     * is_numeric() says no. `\z` is end of input for ICU and PCRE2 alike. It cannot be the
     * shared spelling: PostgreSQL's ARE has no `\z`, and its `$` already means end of string.
     */
    public static function numericStringPattern(): string
    {
        return self::endOfInput(LegacyRelationDeleteRules::NUMERIC_STRING_PATTERN);
    }

    /**
     * NUMERIC_STRING_TRIM_PATTERN, ended the same way (DB-8b).
     */
    public static function numericStringTrimPattern(): string
    {
        return self::endOfInput(LegacyRelationDeleteRules::NUMERIC_STRING_TRIM_PATTERN);
    }

    protected static function endOfInput(string $pattern): string
    {
        return str_ends_with($pattern, '$') ? substr($pattern, 0, -1).'\z' : $pattern;
    }

    /**
     * The JSON path of one top-level member, quoted: `$."name"`.
     */
    public static function memberPath(string $field): string
    {
        return '$.'.json_encode($field, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * `(n(v) <test> OR <an array element names it> OR <an index-keyed object value names it>)`
     */
    protected function names(string $data, string $field, SqlFragment $test): SqlFragment
    {
        $v = new SqlFragment("JSON_EXTRACT({$data}, ?)", [self::memberPath($field)]);
        $element = self::compose("JSON_EXTRACT({v}, CONCAT('\$[', g.i - 1, ']'))", ['v' => $v]);
        $member = self::compose("JSON_EXTRACT({v}, CONCAT('\$.\"', h.i - 1, '\"'))", ['v' => $v]);
        $indexKeyed = self::compose(
            "(CAST(JSON_TYPE({v}) AS BINARY) = 'OBJECT' AND JSON_LENGTH({v}) = (SELECT COUNT(*) FROM JSON_TABLE("
            ."CASE WHEN CAST(JSON_TYPE({v}) AS BINARY) = 'OBJECT' THEN JSON_KEYS({v}) ELSE JSON_ARRAY() END, '\$[*]' COLUMNS (ki FOR ORDINALITY)) AS kk "
            ."WHERE JSON_CONTAINS_PATH({v}, 'one', CONCAT('\$.\"', kk.ki - 1, '\"'))))",
            ['v' => $v],
        );

        return self::compose(
            '({scalar} {test} '
            ."OR EXISTS (SELECT 1 FROM JSON_TABLE(CASE WHEN CAST(JSON_TYPE({v}) AS BINARY) = 'ARRAY' THEN {v} ELSE JSON_ARRAY() END, "
            ."'\$[*]' COLUMNS (i FOR ORDINALITY)) AS g WHERE {element} {test}) "
            .'OR ({indexKeyed} AND EXISTS (SELECT 1 FROM JSON_TABLE('
            ."CASE WHEN CAST(JSON_TYPE({v}) AS BINARY) = 'OBJECT' THEN JSON_KEYS({v}) ELSE JSON_ARRAY() END, "
            ."'\$[*]' COLUMNS (i FOR ORDINALITY)) AS h WHERE {member} {test})))",
            [
                'scalar' => $this->number($v),
                'test' => $test,
                'v' => $v,
                'element' => $this->number($element),
                'indexKeyed' => $indexKeyed,
                'member' => $this->number($member),
            ],
        );
    }

    /**
     * n(e): the id a JSON value names, or NULL.
     */
    protected function number(SqlFragment $e): SqlFragment
    {
        $text = self::compose('CONVERT(JSON_UNQUOTE({e}) USING utf8mb4) COLLATE utf8mb4_bin', ['e' => $e]);

        return self::compose(
            "CASE WHEN CAST(JSON_TYPE({e}) AS BINARY) IN ('INTEGER', 'UNSIGNED INTEGER', 'DOUBLE', 'DECIMAL') "
            .'THEN {numberId} '
            ."WHEN CAST(JSON_TYPE({e}) AS BINARY) = 'STRING' AND {text} REGEXP {pattern} "
            .'THEN {stringId} END',
            [
                'e' => $e,
                'numberId' => self::truncatedId($text),
                'text' => $text,
                'pattern' => new SqlFragment('?', [self::numericStringPattern()]),
                'stringId' => self::truncatedId(self::compose("REGEXP_REPLACE({text}, {trim}, '')", [
                    'text' => $text,
                    'trim' => new SqlFragment('?', [self::numericStringTrimPattern()]),
                ])),
            ],
        );
    }

    /**
     * The integer part of numeric text, as PHP's (int) cast reads it.
     *
     * Without an exponent the text goes through DECIMAL(65,30), exact for every id. With
     * one ("1e4", "1E+2", "1e00004", a large DOUBLE rendered as "1e20") MySQL's DECIMAL
     * cast stops at the `e` and reads 1, so the text goes through DOUBLE first, as PHP's
     * cast does for an exponent string (both round correctly), then back to DECIMAL for
     * the comparison. The `e` is looked for on the binary text (form B, contract 4.12).
     */
    protected static function truncatedId(SqlFragment $text): SqlFragment
    {
        return self::compose(
            "CASE WHEN CAST({t} AS BINARY) LIKE '%e%' OR CAST({t} AS BINARY) LIKE '%E%' "
            .'THEN CAST(TRUNCATE(CAST({t} AS DOUBLE), 0) AS DECIMAL(65,30)) '
            .'ELSE TRUNCATE(CAST({t} AS DECIMAL(65,30)), 0) END',
            ['t' => $text],
        );
    }

    /**
     * Fill $template's `{name}` slots with $parts, keeping every part's bindings in the
     * order its slot appears. The template itself has no `?`.
     *
     * @param  array<string, SqlFragment>  $parts
     */
    protected static function compose(string $template, array $parts): SqlFragment
    {
        $bindings = [];

        $sql = preg_replace_callback('/\{(\w+)\}/', function (array $slot) use ($parts, &$bindings): string {
            $part = $parts[$slot[1]];
            array_push($bindings, ...$part->bindings);

            return $part->sql;
        }, $template);

        return new SqlFragment((string) $sql, $bindings);
    }
}
