<?php

namespace App\Realtime;

use App\Support\Query\Operators;
use App\Support\Query\QueryDTO;
use Modules\Records\app\Models\Record;

/**
 * Evaluates whether a Record matches a QueryDTO's conditions in memory.
 *
 * Reuses the same operator semantics as RecordQueryBuilder but
 * evaluates against a single record instead of building SQL.
 * Supports $or, $and logical groups and nested JSON fields (dot notation).
 */
class RealtimeQueryMatcher
{
    protected const TABLE_COLUMNS = ['id', 'created_at', 'updated_at'];

    public function matches(Record $record, QueryDTO $query): bool
    {
        return $this->evaluateConditions($record, $query->conditions);
    }

    /** @param array<string> $fields */
    public function referencesAnyField(QueryDTO $query, array $fields): bool
    {
        return $this->conditionsReferenceFields($query->conditions, $fields);
    }

    /**
     * @param  array<int, array<string, mixed>>  $conditions
     * @param  array<string>  $fields
     */
    protected function conditionsReferenceFields(array $conditions, array $fields): bool
    {
        foreach ($conditions as $condition) {
            if (isset($condition['conditions']) && is_array($condition['conditions'])) {
                if ($this->conditionsReferenceFields($condition['conditions'], $fields)) {
                    return true;
                }

                continue;
            }

            $field = $condition['field'] ?? null;
            if (! is_string($field)) {
                continue;
            }

            foreach ($fields as $restrictedField) {
                // The field, anything beneath it, or a parent that contains it (REL-04C).
                if ($field === $restrictedField
                    || str_starts_with($field, $restrictedField.'.')
                    || str_starts_with($restrictedField, $field.'.')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<int, array{field: string, operator: Operators, value: mixed}|array{logic: 'or'|'and', conditions: array}>  $conditions
     */
    protected function evaluateConditions(Record $record, array $conditions): bool
    {
        foreach ($conditions as $condition) {
            if (isset($condition['logic'])) {
                if (! $this->evaluateLogicGroup($record, $condition['logic'], $condition['conditions'])) {
                    return false;
                }

                continue;
            }
            if (! $this->evaluateCondition($record, $condition)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<int, array{field: string, operator: Operators, value: mixed}|array{logic: 'or'|'and', conditions: array}>  $conditions
     */
    protected function evaluateLogicGroup(Record $record, string $logic, array $conditions): bool
    {
        if ($logic === 'or') {
            foreach ($conditions as $c) {
                if (isset($c['logic'])) {
                    if ($this->evaluateLogicGroup($record, $c['logic'], $c['conditions'])) {
                        return true;
                    }
                } elseif ($this->evaluateCondition($record, $c)) {
                    return true;
                }
            }

            return false;
        }

        return $this->evaluateConditions($record, $conditions);
    }

    /**
     * @param  array{field: string, operator: Operators, value: mixed}  $condition
     */
    protected function evaluateCondition(Record $record, array $condition): bool
    {
        $field = $condition['field'];
        $operator = $condition['operator'];
        $expected = $condition['value'];

        $actual = $this->resolveFieldValue($record, $field);

        return $this->evaluate($operator, $actual, $expected);
    }

    /**
     * Resolve field value from record. Supports dot notation for nested JSON: author.name, address.city.
     */
    protected function resolveFieldValue(Record $record, string $field): mixed
    {
        if ($field === 'createdAt') {
            $field = 'created_at';
        }
        if ($field === 'updatedAt') {
            $field = 'updated_at';
        }

        if (in_array($field, self::TABLE_COLUMNS, true)) {
            return $record->{$field};
        }

        return $this->getNestedValue($record->data ?? [], $field);
    }

    /**
     * Get nested value from array using dot notation. E.g. author.name -> $data['author']['name'].
     */
    protected function getNestedValue(array $data, string $path): mixed
    {
        $keys = explode('.', $path);
        $current = $data;

        foreach ($keys as $key) {
            if (! is_array($current) || ! array_key_exists($key, $current)) {
                return null;
            }
            $current = $current[$key];
        }

        return $current;
    }

    protected function evaluate(Operators $operator, mixed $actual, mixed $expected): bool
    {
        return match ($operator) {
            Operators::Eq => $actual == $expected,
            Operators::Ne => $actual != $expected,
            Operators::Gt => $actual > $expected,
            Operators::Gte => $actual >= $expected,
            Operators::Lt => $actual < $expected,
            Operators::Lte => $actual <= $expected,
            Operators::In => in_array($actual, (array) $expected),
            Operators::Nin => ! in_array($actual, (array) $expected),
            Operators::Exists => $expected ? ($actual !== null) : ($actual === null),
            Operators::Regex => is_string($actual) && @preg_match("/{$expected}/", $actual) === 1,
        };
    }
}
