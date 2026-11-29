<?php

namespace App\Support\Database\Dialect\Postgres;

use App\Support\Database\Dialect\Contracts\JsonSql;
use App\Support\Database\Dialect\SqlFragment;

/**
 * records.data is jsonb. `->` keeps a value as jsonb, `->>` renders it as text, and
 * jsonb_typeof() reads the stored type. Moved unchanged from RecordQueryBuilder, except
 * the D4 string comparison and sort key.
 */
class PostgresJsonSql implements JsonSql
{
    public function textPath(string $field): string
    {
        $parts = $this->quotedParts($field);

        if (count($parts) === 1) {
            return "data->>{$parts[0]}";
        }

        $chain = 'data';
        foreach (array_slice($parts, 0, -1) as $p) {
            $chain .= "->{$p}";
        }

        return "{$chain}->>{$parts[array_key_last($parts)]}";
    }

    public function jsonPath(string $field): string
    {
        return 'data'.implode('', array_map(static fn (string $p): string => "->{$p}", $this->quotedParts($field)));
    }

    public function stringValue(string $field): string
    {
        return "(CASE WHEN jsonb_typeof({$this->jsonPath($field)}) = 'string' THEN {$this->textPath($field)} END)";
    }

    public function booleanValue(string $field): string
    {
        return "(CASE WHEN jsonb_typeof({$this->jsonPath($field)}) = 'boolean' THEN {$this->textPath($field)} END)";
    }

    public function numericValue(string $field): string
    {
        return "(CASE WHEN jsonb_typeof({$this->jsonPath($field)}) = 'number' THEN ({$this->textPath($field)})::numeric END)";
    }

    public function isJsonNull(string $field): string
    {
        return "(jsonb_typeof({$this->jsonPath($field)}) = 'null')";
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
        return "({$this->textPath($field)})::numeric";
    }

    public function stringEquals(string $stringExpr, string $value): SqlFragment
    {
        return new SqlFragment("({$stringExpr} IS NOT NULL AND {$stringExpr} = ?)", [$value]);
    }

    /**
     * [PG-CHANGE D4] (PGC-4): byte order. Under the database collation (en_US.UTF-8 on
     * most installs) "a" < "B", and the answer changed with the server's locale; "C"
     * compares the UTF-8 bytes, which is code point order, the order the MySQL family
     * gives with a binary comparison.
     */
    public function stringComparisonValue(string $field): string
    {
        return "({$this->stringValue($field)} COLLATE \"C\")";
    }

    /**
     * [PG-CHANGE D4, D4a] (PGC-4, PGC-5): strings and booleans only, in byte order.
     *
     * The key used to be `data->>'f'`, the text rendering of anything stored, so arrays
     * and objects sorted among the strings by their jsonb rendering, and numbers did too
     * on a field declared as text. No other engine renders containers and numbers the same
     * way (key order, spacing, `1.50` against `1.5`), so they leave the text key: numbers
     * are ordered by numericValue(), which every ordering now puts first, and containers
     * and JSON null join the missing group.
     */
    public function textSortKey(string $field): string
    {
        $json = $this->jsonPath($field);
        $text = $this->textPath($field);

        return "((CASE jsonb_typeof({$json}) WHEN 'string' THEN {$text} WHEN 'boolean' THEN {$text} END) COLLATE \"C\")";
    }

    /** A bound number is compared as numeric already. */
    public function numericOperand(): string
    {
        return '?';
    }

    /** The key is never cut on PostgreSQL. */
    public function textSortOperand(): string
    {
        return '?';
    }

    /** Moved unchanged from AnalyticsService::getEventsOverTime(). */
    public function calendarDate(string $column): string
    {
        return "{$column}::date";
    }

    /**
     * @return array<int, string>
     */
    protected function quotedParts(string $field): array
    {
        return array_map(
            static fn (string $p): string => "'".str_replace("'", "''", $p)."'",
            explode('.', $field),
        );
    }
}
