<?php

namespace App\Support\Database\Dialect\Contracts;

use App\Support\Database\Dialect\SqlFragment;

/**
 * SQL expressions over `records.data` for the query engine (RecordQueryBuilder).
 *
 * Every $field has passed RecordQueryParser::validateFieldName(): dot-separated segments
 * of [a-zA-Z0-9_], so it can be interpolated into a JSON path. Every expression is total:
 * it yields NULL, never an error, for a value of the wrong type or a missing key.
 */
interface JsonSql
{
    /** The value as text: NULL for a missing key and for a stored JSON null. */
    public function textPath(string $field): string;

    /** The value kept as JSON: NULL only for a missing key. */
    public function jsonPath(string $field): string;

    /** The text of a stored JSON string; NULL for any other type. */
    public function stringValue(string $field): string;

    /** 'true' or 'false' for a stored JSON boolean; NULL for any other type. */
    public function booleanValue(string $field): string;

    /** A stored JSON number as an exact numeric; NULL for any other type. */
    public function numericValue(string $field): string;

    /** True when the key is present and stored as JSON null. */
    public function isJsonNull(string $field): string;

    /** True when the key is absent ($exists). */
    public function keyMissing(string $field): string;

    /** True when the key is absent or JSON null ($ne, $nin). */
    public function textIsNull(string $field): string;

    /** The text path cast to numeric (legacy jsonExtract($field, true)). */
    public function textAsNumeric(string $field): string;

    /**
     * $stringExpr equals $value exactly: same characters, trailing spaces significant.
     * Never NULL for a non-NULL $stringExpr.
     */
    public function stringEquals(string $stringExpr, string $value): SqlFragment;

    /** The string operand side of `<`, `<=`, `>`, `>=` against a string (D4). */
    public function stringComparisonValue(string $field): string;

    /** The text sort key of a non-numeric ordering (D4, P4). */
    public function textSortKey(string $field): string;
}
