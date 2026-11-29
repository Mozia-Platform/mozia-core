<?php

namespace App\Support\Database\Dialect\Postgres;

use App\Support\Database\Dialect\Contracts\JsonSql;
use App\Support\Database\Dialect\SqlFragment;

/**
 * records.data is jsonb. `->` keeps a value as jsonb, `->>` renders it as text, and
 * jsonb_typeof() reads the stored type. Moved unchanged from RecordQueryBuilder.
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

    public function stringComparisonValue(string $field): string
    {
        return $this->stringValue($field);
    }

    public function textSortKey(string $field): string
    {
        return $this->textPath($field);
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
