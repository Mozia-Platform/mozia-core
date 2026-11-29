<?php

namespace App\Support\Database\Dialect\MySql;

use App\Support\Database\Dialect\Contracts\JsonSql;
use App\Support\Database\Dialect\SqlFragment;

/**
 * MySQL stores JSON in a binary, normalised form; MariaDB stores it as LONGTEXT with a
 * JSON_VALID check, verbatim. JSON_EXTRACT returns JSON (a JSON null is not SQL NULL),
 * so the scalar expressions read JSON_TYPE() and unquote. Moved unchanged from
 * RecordQueryBuilder; the P2 path quoting and the P4 text key are DB-4.
 */
class MySqlFamilyJsonSql implements JsonSql
{
    public function textPath(string $field): string
    {
        return "json_extract(data, '\$.{$field}')";
    }

    public function jsonPath(string $field): string
    {
        return $this->textPath($field);
    }

    public function stringValue(string $field): string
    {
        $json = $this->textPath($field);

        return "(CASE WHEN JSON_TYPE({$json}) = 'STRING' THEN JSON_UNQUOTE({$json}) END)";
    }

    /**
     * MariaDB stores JSON as LONGTEXT, so the value still has to be unquoted before it can
     * be compared; MySQL needs the same unquote to leave JSON-typed comparison behind.
     */
    public function booleanValue(string $field): string
    {
        $json = $this->textPath($field);

        return "(CASE WHEN JSON_TYPE({$json}) = 'BOOLEAN' THEN JSON_UNQUOTE({$json}) END)";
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

        return "(CASE WHEN JSON_TYPE({$json}) IN ('INTEGER', 'UNSIGNED INTEGER', 'DOUBLE', 'DECIMAL') "
            ."THEN CAST(JSON_UNQUOTE({$json}) AS DECIMAL(65,30)) END)";
    }

    public function isJsonNull(string $field): string
    {
        return "(JSON_TYPE({$this->textPath($field)}) = 'NULL')";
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
     * FIX-QUERY-C5: the length guard, because the collation behind MariaDB's comparison is
     * PAD SPACE and would equate "John" with "John ".
     */
    public function stringEquals(string $stringExpr, string $value): SqlFragment
    {
        return new SqlFragment(
            "({$stringExpr} IS NOT NULL AND {$stringExpr} = ? AND CHAR_LENGTH({$stringExpr}) = CHAR_LENGTH(?))",
            [$value, $value],
        );
    }

    public function stringComparisonValue(string $field): string
    {
        return $this->stringValue($field);
    }

    public function textSortKey(string $field): string
    {
        return $this->textPath($field);
    }
}
