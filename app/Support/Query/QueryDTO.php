<?php

namespace App\Support\Query;

class QueryDTO
{
    /**
     * @param  array<int, array{field: string, operator: Operators, value: mixed}|array{logic: 'or'|'and', conditions: array}>  $conditions
     * @param  array<int, array{field: string, direction: 'asc'|'desc'}>  $orders
     * @param  string|null  $cursor  Opaque cursor token for cursor-based pagination
     * @param  'after'|'before'  $cursorDirection  Whether to fetch records after or before the cursor
     * @param  bool  $includeTotal  When false, skip the count query for performance
     */
    public function __construct(
        public readonly array $conditions = [],
        public readonly array $orders = [],
        public readonly int $limit = 20,
        public readonly int $skip = 0,
        public readonly ?string $cursor = null,
        public readonly string $cursorDirection = 'after',
        public readonly bool $includeTotal = true,
    ) {}

    /**
     * Every record-data field this query reads, from conditions and ordering alike.
     *
     * Table columns are excluded: they are not record data and carry no field ACL.
     *
     * @return array<int, string>
     */
    public function referencedDataFields(): array
    {
        $fields = self::fieldsInConditions($this->conditions);

        foreach ($this->orders as $order) {
            $name = self::fieldName($order['field'] ?? null);

            if ($name !== null) {
                $fields[] = $name;
            }
        }

        return array_values(array_unique($fields));
    }

    /**
     * @param  array<int, mixed>  $conditions
     * @return array<int, string>
     */
    protected static function fieldsInConditions(array $conditions): array
    {
        $fields = [];

        foreach ($conditions as $condition) {
            if (! is_array($condition)) {
                continue;
            }

            if (isset($condition['conditions']) && is_array($condition['conditions'])) {
                $fields = array_merge($fields, self::fieldsInConditions($condition['conditions']));

                continue;
            }

            $name = self::fieldName($condition['field'] ?? null);

            if ($name !== null) {
                $fields[] = $name;
            }
        }

        return $fields;
    }

    /**
     * A field name as a string, or null if this is not one.
     *
     * `json_decode` turns the object key `"100"` into the PHP int `100`, so a numeric
     * field name arrives here as an int. Rejecting it as "not a string" would quietly
     * exempt exactly that field from the visibility check.
     */
    protected static function fieldName(mixed $field): ?string
    {
        return is_string($field) || is_int($field) || is_float($field) ? (string) $field : null;
    }

    public function usesCursor(): bool
    {
        return $this->cursor !== null;
    }

    /**
     * Whether this query is answered by keyset pagination, and so carries next_cursor and
     * prev_cursor: any cursor request, and also the first page of anything a cursor can
     * continue -- no skip, and at most one order field (RecordQueryParser refuses a
     * cursor on more). REL-04 (#14): without the second half a client had no way to start
     * a cursor walk except by forging a token. The rows of that first page are the rows
     * the offset path would return; only the metadata is added.
     */
    public function usesKeyset(): bool
    {
        return $this->usesCursor() || ($this->skip === 0 && count($this->orders) <= 1);
    }
}
