<?php

namespace App\Support\Database\Dialect\MySql;

use App\Support\Database\Dialect\Contracts\JsonSql;
use App\Support\Database\Dialect\SqlFragment;

/**
 * MySQL stores JSON in a binary, normalised form; MariaDB stores it as LONGTEXT with a
 * JSON_VALID check, verbatim. JSON_EXTRACT returns JSON (a JSON null is not SQL NULL),
 * so the scalar expressions read JSON_TYPE() and unquote.
 *
 * C1 (contract 4.12, form B): the text JSON_TYPE() and JSON_UNQUOTE() return is utf8mb4_bin
 * and COERCIBLE, like a literal or a parameter in the connection collation, and the server
 * refuses the mix (1267/1270/1271). Every JSON_TYPE() is therefore read as
 * CAST(JSON_TYPE(x) AS BINARY) before it is compared with a type name, and an unquoted value
 * that is compared is cast to binary too. A byte comparison is exact (D4), so nothing about
 * the answers changes; the statements simply run.
 *
 * Record order and string comparison are byte order (D4): a binary cast, which is the
 * same on MySQL and MariaDB whatever the column and connection collations are, compares
 * the UTF-8 bytes -- code point order -- with trailing spaces significant, as COLLATE "C"
 * does on PostgreSQL.
 */
class MySqlFamilyJsonSql implements JsonSql
{
    /**
     * Q7: how much of a text sort key takes part in the order, in bytes. Both engines sort
     * only the first `max_sort_length` bytes of a string (1024 by default), while `=` and
     * `>` compare all of it, so an uncut key let the ORDER BY and the cursor comparator
     * disagree about two long strings that share a prefix, and a walk skipped or repeated
     * them. The key and the cursor value are cut to the same 1024 bytes instead; strings
     * equal that far are ordered by id. `max_sort_length` must stay at 1024 or above.
     */
    public const SORT_KEY_BYTES = 1024;

    /**
     * P2: every member is quoted. `$.10` is a syntax error on MySQL (3143) and `$.9lives`
     * is not a valid unquoted member either, so a digit-leading key -- first-class since R6
     * -- answered 500. A quoted member is always an object key, never an array index, which
     * is also what PostgreSQL's `->'10'` means.
     *
     * RecordQueryParser::validateFieldName() admits only [a-zA-Z0-9_] segments, so nothing
     * inside the quotes needs escaping; anything else is refused here rather than built.
     */
    public function textPath(string $field): string
    {
        $members = '';

        foreach (explode('.', $field) as $member) {
            if (preg_match('/^[a-zA-Z0-9_]+$/', $member) !== 1) {
                throw new \InvalidArgumentException("Invalid record field path [{$field}].");
            }

            $members .= ".\"{$member}\"";
        }

        return "json_extract(data, '\${$members}')";
    }

    public function jsonPath(string $field): string
    {
        return $this->textPath($field);
    }

    public function stringValue(string $field): string
    {
        $json = $this->textPath($field);

        // The THEN text stays character text: every consumer casts it (stringEquals,
        // stringComparisonValue, textSortKey: form B) or converts it (the $regex subject,
        // form T) where it is used.
        return "(CASE WHEN CAST(JSON_TYPE({$json}) AS BINARY) = 'STRING' THEN JSON_UNQUOTE({$json}) END)";
    }

    /**
     * MariaDB stores JSON as LONGTEXT, so the value still has to be unquoted before it can
     * be compared; MySQL needs the same unquote to leave JSON-typed comparison behind.
     */
    public function booleanValue(string $field): string
    {
        $json = $this->textPath($field);

        // Binary THEN: typedEqualityPredicate compares it with `= ?` ('true'/'false').
        return "(CASE WHEN CAST(JSON_TYPE({$json}) AS BINARY) = 'BOOLEAN' THEN CAST(JSON_UNQUOTE({$json}) AS BINARY) END)";
    }

    /**
     * UNSIGNED INTEGER belongs in this list.
     *
     * MySQL reports a large positive JSON integer as UNSIGNED INTEGER, not INTEGER, so
     * omitting it sent every such row down the ELSE branch to NULL and silently dropped it
     * from the result -- 9007199254740992, 9007199254740993 and the int64 maximum all
     * vanished on MySQL while MariaDB, which reports INTEGER, kept them. Run 41574261041
     * read every stage separately and found storage, extraction, the cast, the PHP operand
     * and both bindings exact on MySQL, which left the type name as the only candidate.
     *
     * Scale 30 rather than 10 is an approved experiment, not a settled contract. At scale
     * 10 a stored 0.00000000001 rounded to zero, so it was neither greater than nor less
     * than zero and disappeared from both sides of a range query. 65 digits still bound
     * the whole representation to 35 integral digits (contract OPEN 3.a).
     */
    public function numericValue(string $field): string
    {
        $json = $this->textPath($field);

        return "(CASE WHEN CAST(JSON_TYPE({$json}) AS BINARY) IN ('INTEGER', 'UNSIGNED INTEGER', 'DOUBLE', 'DECIMAL') "
            ."THEN CAST(JSON_UNQUOTE({$json}) AS DECIMAL(65,30)) END)";
    }

    public function isJsonNull(string $field): string
    {
        return "(CAST(JSON_TYPE({$this->textPath($field)}) AS BINARY) = 'NULL')";
    }

    public function keyMissing(string $field): string
    {
        return "({$this->jsonPath($field)} IS NULL)";
    }

    public function textIsNull(string $field): string
    {
        return "({$this->textPath($field)} IS NULL)";
    }

    public function textAsNumeric(string $field): string
    {
        return $this->textPath($field);
    }

    /**
     * F-DB4-1: byte equality, as PostgreSQL's deterministic collation gives: case, accents
     * and trailing spaces all significant, the same on MySQL and MariaDB.
     *
     * The comparison used to follow the collation of the JSON_UNQUOTE() result, which on
     * MariaDB is the connection's: PAD SPACE (FIX-QUERY-C5 added a CHAR_LENGTH guard for
     * "John" against "John "), and case- and accent-insensitive under a `_ci` default.
     * Binary operands on both sides take the collation out of it, as the D4 ordering does,
     * and need no guard. One binding.
     */
    public function stringEquals(string $stringExpr, string $value): SqlFragment
    {
        return new SqlFragment(
            "({$stringExpr} IS NOT NULL AND CAST({$stringExpr} AS BINARY) = CAST(? AS BINARY))",
            [$value],
        );
    }

    /**
     * D4: byte order. The comparison used to follow the collation of the JSON_UNQUOTE()
     * result, which is not the same on MySQL and MariaDB and is PAD SPACE on MariaDB's
     * utf8mb4_bin. A bound string compared with a binary string is compared as binary.
     */
    public function stringComparisonValue(string $field): string
    {
        return "CAST({$this->stringValue($field)} AS BINARY)";
    }

    /**
     * P4, D4, D4a: the text of a stored string or boolean, in byte order, cut to
     * SORT_KEY_BYTES (Q7). The key used to be the JSON_EXTRACT() result itself: a JSON
     * value on MySQL, and on MariaDB the quoted rendering, so `"b"` sorted by its quote
     * mark and containers and numbers sorted among the strings.
     */
    public function textSortKey(string $field): string
    {
        $json = $this->textPath($field);
        $bytes = self::SORT_KEY_BYTES;

        return "LEFT(CAST((CASE CAST(JSON_TYPE({$json}) AS BINARY) WHEN 'STRING' THEN JSON_UNQUOTE({$json}) "
            ."WHEN 'BOOLEAN' THEN JSON_UNQUOTE({$json}) END) AS BINARY), {$bytes})";
    }

    /**
     * Q9: MySQL compares a DECIMAL with a string operand as DOUBLE, and PDO sends a PHP
     * float as a string, so `0.1` was compared inexactly. The operand is made the same
     * DECIMAL(65,30) as numericValue().
     */
    public function numericOperand(): string
    {
        return 'CAST(? AS DECIMAL(65,30))';
    }

    /** Q7: the cursor value cut exactly as textSortKey() cuts the stored one. */
    public function textSortOperand(): string
    {
        return 'LEFT(CAST(? AS BINARY), '.self::SORT_KEY_BYTES.')';
    }

    /** Moved unchanged from AnalyticsService::getEventsOverTime() (also SQLite's form). */
    public function calendarDate(string $column): string
    {
        return "DATE({$column})";
    }
}
