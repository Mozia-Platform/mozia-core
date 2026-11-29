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

    /**
     * The string operand side of `<`, `<=`, `>`, `>=` against a string (D4): the stored
     * string compared byte for byte, which in UTF-8 is code point order, with trailing
     * spaces significant. NULL for any other type.
     */
    public function stringComparisonValue(string $field): string;

    /**
     * The text sort key of an ordering (D4, D4a, P4): the text of a stored string or
     * boolean, in byte order. NULL for numbers, containers, JSON null and a missing key;
     * numbers have their own key (numericValue), the rest sort with the missing group.
     */
    public function textSortKey(string $field): string;

    /**
     * The placeholder a numeric operand is bound through (Q9): the engine has to compare
     * it with numericValue() exactly, not as a double.
     */
    public function numericOperand(): string;

    /**
     * The placeholder a cursor value is bound through when it is compared with
     * textSortKey(), so both sides are cut the same way when the key is (Q7).
     */
    public function textSortOperand(): string;

    /**
     * The calendar date of a timestamp column, for grouping by day. Not a JSON expression:
     * the one temporal expression the query layer needs (analytics), kept here until a
     * temporal concern is worth its own interface. Timestamps are stored in UTC on every
     * engine (D6), so the date is the UTC date.
     */
    public function calendarDate(string $column): string;
}
