<?php

namespace App\Support\Query;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

class RecordQueryBuilder
{
    protected const ALLOWED_TABLE_COLUMNS = ['id', 'created_at', 'updated_at'];

    /**
     * Build a query from a QueryDTO without executing. Used for EXPLAIN / DevTools.
     */
    public function buildForExplain(Collection $collection, QueryDTO $query): Builder
    {
        $builder = Record::query()->where('collection_id', $collection->id);
        $this->applyConditions($builder, $query->conditions);
        $this->applyOrdering($builder, $query->orders, $collection);

        return $builder;
    }

    /**
     * Build and execute a query from a QueryDTO, returning paginated results.
     * Supports both offset and cursor-based pagination.
     *
     * @return array{items: \Illuminate\Database\Eloquent\Collection, total: int|null, next_cursor?: string|null, prev_cursor?: string|null}
     */
    public function execute(Collection $collection, QueryDTO $query): array
    {
        $builder = Record::query()->where('collection_id', $collection->id);

        $this->applyConditions($builder, $query->conditions);

        $total = $query->includeTotal ? $builder->count() : null;

        if ($query->usesCursor()) {
            return $this->executeCursorQuery($builder, $query, $total ?? 0, $collection);
        }

        $this->applyOrdering($builder, $query->orders, $collection);

        $items = $builder
            ->skip($query->skip)
            ->take($query->limit)
            ->get();

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Execute a cursor-based paginated query.
     *
     * @return array{items: \Illuminate\Database\Eloquent\Collection, total: int, next_cursor: string|null, prev_cursor: string|null}
     */
    protected function executeCursorQuery(Builder $builder, QueryDTO $query, int $total, Collection $collection): array
    {
        $primaryOrderField = $this->primaryOrderField($query->orders);
        $decoded = $this->decodeCursor($query->cursor, $primaryOrderField);
        $orderDirection = $this->primaryOrderDirection($query->orders);

        if ($decoded) {
            $direction = $query->cursorDirection;

            $operator = ($direction === 'after')
                ? ($orderDirection === 'desc' ? '<' : '>')
                : ($orderDirection === 'desc' ? '>' : '<');

            $this->applyCursorConstraint(
                $builder, $primaryOrderField, $decoded['value'], $decoded['id'], $operator,
                $collection, $direction === 'after',
            );
        }

        // applyOrdering appends the id tiebreaker itself, so the ORDER BY here is
        // identical to the unpaginated one by construction.
        $this->applyOrdering($builder, $query->orders, $collection);

        $items = $builder->take($query->limit + 1)->get();

        $hasMore = $items->count() > $query->limit;
        if ($hasMore) {
            $items = $items->slice(0, $query->limit)->values();
        }

        $nextCursor = $hasMore && $items->isNotEmpty()
            ? $this->encodeCursor($items->last(), $primaryOrderField)
            : null;

        $prevCursor = $decoded && $items->isNotEmpty()
            ? $this->encodeCursor($items->first(), $primaryOrderField)
            : null;

        return [
            'items' => $items,
            'total' => $total,
            'next_cursor' => $nextCursor,
            'prev_cursor' => $prevCursor,
        ];
    }

    /**
     * Determine the primary sort direction (defaults to desc).
     */
    protected function primaryOrderDirection(array $orders): string
    {
        if (empty($orders)) {
            return 'desc';
        }

        return $orders[0]['direction'] ?? 'desc';
    }

    /**
     * Determine the primary cursor field, defaulting to created_at when no explicit order exists.
     */
    protected function primaryOrderField(array $orders): string
    {
        if (empty($orders)) {
            return 'created_at';
        }

        return $this->normalizeOrderField($orders[0]['field'] ?? 'created_at');
    }

    /**
     * @return array{id: int, field: string, value: mixed}|null
     */
    protected function decodeCursor(?string $cursor, string $primaryField): ?array
    {
        if ($cursor === null) {
            return null;
        }

        $json = base64_decode($cursor, true);
        if ($json === false) {
            return null;
        }

        $data = json_decode($json, true);
        if (! is_array($data) || ! isset($data['id'])) {
            return null;
        }

        // array_key_exists, not isset: a null sort value is a legitimate cursor position
        // now that missing values sort into their own group. isset() is false for null,
        // so the token was silently discarded, no keyset constraint was applied, and the
        // next page restarted from the first record -- a walk that never terminated
        // rather than one that stopped early.
        if (array_key_exists('field', $data) && array_key_exists('value', $data)) {
            if ($this->normalizeOrderField((string) $data['field']) !== $primaryField) {
                return null;
            }

            return [
                'id' => (int) $data['id'],
                'field' => $primaryField,
                // The raw value, exactly as the record held it. Each sort key derives
                // its own view of it through sortKeyValue(), so normalising here would
                // throw away what the text key needs on an undeclared field.
                'value' => $this->normalizeCursorValue($primaryField, $data['value']),
            ];
        }

        if ($primaryField === 'created_at' && isset($data['created_at'])) {
            return [
                'id' => (int) $data['id'],
                'field' => 'created_at',
                'value' => $this->normalizeCursorValue('created_at', $data['created_at']),
            ];
        }

        return null;
    }

    protected function encodeCursor(Record $record, string $primaryField): string
    {
        return base64_encode(json_encode([
            'id' => $record->id,
            'field' => $primaryField,
            'value' => $this->cursorValueFromRecord($record, $primaryField),
        ]));
    }

    /**
     * @param  array<int, array{field: string, operator: Operators, value: mixed}|array{logic: 'or'|'and', conditions: array}>  $conditions
     */
    protected function applyConditions(Builder $builder, array $conditions): void
    {
        foreach ($conditions as $condition) {
            if (isset($condition['logic'])) {
                $this->applyLogicGroup($builder, $condition['logic'], $condition['conditions']);

                continue;
            }
            $this->applyCondition($builder, $condition['field'], $condition['operator'], $condition['value']);
        }
    }

    /**
     * @param  array<int, array{field: string, operator: Operators, value: mixed}|array{logic: 'or'|'and', conditions: array}>  $conditions
     */
    protected function applyLogicGroup(Builder $builder, string $logic, array $conditions): void
    {
        if ($logic === 'or') {
            $builder->where(function (Builder $q) use ($conditions): void {
                $first = true;
                foreach ($conditions as $c) {
                    $apply = function (Builder $target) use ($c): void {
                        if (isset($c['logic'])) {
                            $this->applyLogicGroup($target, $c['logic'], $c['conditions']);
                        } else {
                            $this->applyCondition($target, $c['field'], $c['operator'], $c['value']);
                        }
                    };
                    if ($first) {
                        $apply($q);
                        $first = false;
                    } else {
                        $q->orWhere(fn (Builder $inner) => $apply($inner));
                    }
                }
            });

            return;
        }

        foreach ($conditions as $c) {
            if (isset($c['logic'])) {
                $this->applyLogicGroup($builder, $c['logic'], $c['conditions']);
            } else {
                $this->applyCondition($builder, $c['field'], $c['operator'], $c['value']);
            }
        }
    }

    protected function applyCondition(Builder $builder, string $field, Operators $operator, mixed $value): void
    {
        if (in_array($field, self::ALLOWED_TABLE_COLUMNS, true)) {
            $this->applyTableColumnCondition($builder, $field, $operator, $value);

            return;
        }

        if ($field === 'createdAt' || $field === 'updatedAt') {
            $tableField = $field === 'createdAt' ? 'created_at' : 'updated_at';
            $this->applyTableColumnCondition($builder, $tableField, $operator, $value);

            return;
        }

        RecordQueryParser::validateFieldName($field);

        $this->applyJsonCondition($builder, $field, $operator, $value);
    }

    protected function applyTableColumnCondition(Builder $builder, string $column, Operators $operator, mixed $value): void
    {
        match ($operator) {
            Operators::Eq => $builder->where($column, '=', $value),
            Operators::Ne => $builder->where($column, '!=', $value),
            Operators::Gt => $builder->where($column, '>', $value),
            Operators::Gte => $builder->where($column, '>=', $value),
            Operators::Lt => $builder->where($column, '<', $value),
            Operators::Lte => $builder->where($column, '<=', $value),
            Operators::In => $builder->whereIn($column, (array) $value),
            Operators::Nin => $builder->whereNotIn($column, (array) $value),
            Operators::Exists => $value ? $builder->whereNotNull($column) : $builder->whereNull($column),
            Operators::Regex => $builder->where($column, 'REGEXP', $value),
        };
    }

    protected function applyJsonCondition(Builder $builder, string $field, Operators $operator, mixed $value): void
    {
        // A numeric operand makes a numeric predicate. Range operators have always done
        // this; equality joins them because without it the engines compare in a numeric
        // context anyway -- `json_extract(...) = 0` matched a row storing the string
        // "not-a-number" on MariaDB, which is the eq_zero case in C3b.
        $numericOperand = is_int($value) || is_float($value);
        $useNumeric = $numericOperand && in_array(
            $operator,
            [Operators::Gt, Operators::Gte, Operators::Lt, Operators::Lte, Operators::Eq],
            true,
        );

        $extract = $useNumeric
            ? $this->jsonNumericExpression($field)
            : $this->jsonExtract($field);
        $nullCheck = $this->jsonNullCheck($field);

        match ($operator) {
            Operators::Eq => $useNumeric
                ? $builder->whereRaw("{$extract} = ?", [$value])
                : $this->applyEqCondition($builder, $extract, $value),
            Operators::Ne => $builder->where(function (Builder $q) use ($extract, $value, $nullCheck): void {
                $q->whereRaw("({$nullCheck} OR {$extract} != ?)", [$value]);
            }),
            Operators::Gt => $builder->whereRaw("{$extract} > ?", [$value]),
            Operators::Gte => $builder->whereRaw("{$extract} >= ?", [$value]),
            Operators::Lt => $builder->whereRaw("{$extract} < ?", [$value]),
            Operators::Lte => $builder->whereRaw("{$extract} <= ?", [$value]),
            Operators::In => $builder->where(function (Builder $q) use ($field, $value): void {
                $extract = $this->jsonExtract($field);
                $placeholders = implode(',', array_fill(0, count((array) $value), '?'));
                $q->whereRaw("{$extract} IN ({$placeholders})", array_values((array) $value));
            }),
            Operators::Nin => $builder->where(function (Builder $q) use ($field, $value): void {
                $extract = $this->jsonExtract($field);
                $placeholders = implode(',', array_fill(0, count((array) $value), '?'));
                $q->whereRaw("({$extract} IS NULL OR {$extract} NOT IN ({$placeholders}))", array_values((array) $value));
            }),
            Operators::Exists => $value
                ? $builder->whereRaw("NOT ({$nullCheck})")
                : $builder->whereRaw($nullCheck),
            Operators::Regex => $this->applyRegexCondition($builder, $extract, $value),
        };
    }

    protected function applyEqCondition(Builder $builder, string $extract, mixed $value): void
    {
        if (is_bool($value)) {
            $str = $value ? 'true' : 'false';
            $builder->whereRaw("{$extract} = ?", [$str]);
        } else {
            $builder->whereRaw("{$extract} = ?", [$value]);
        }
    }

    protected function applyRegexCondition(Builder $builder, string $extract, string $value): void
    {
        $driver = Record::query()->getConnection()->getDriverName();

        if ($driver === 'pgsql') {
            $builder->whereRaw("{$extract} ~ ?", [$value]);
        } else {
            $builder->whereRaw("{$extract} REGEXP ?", [$value]);
        }
    }

    /**
     * Returns SQL expression that is true when the JSON path is null/missing.
     */
    protected function jsonNullCheck(string $field): string
    {
        $path = $this->jsonPathExpression($field);

        return "({$path} IS NULL)";
    }

    /**
     * @param  array<int, array{field: string, direction: 'asc'|'desc'}>  $orders
     */
    protected function applyOrdering(Builder $builder, array $orders, Collection $collection): void
    {
        if (empty($orders)) {
            // Left exactly as it was, deliberately. Adding an id tiebreaker here flips
            // the order of records sharing a created_at second, which four existing
            // filtering tests depend on, and the default listing is not what this change
            // is about. The non-cursor default page and a cursor page therefore still
            // disagree about created_at ties -- a pre-existing gap, reported rather than
            // quietly changed here.
            $builder->latest();

            return;
        }

        $sortsOnId = false;

        foreach ($orders as $order) {
            $field = $this->normalizeOrderField($order['field']);
            $direction = $order['direction'];

            if (in_array($field, self::ALLOWED_TABLE_COLUMNS, true)) {
                $builder->orderBy($field, $direction);
                $sortsOnId = $sortsOnId || $field === 'id';

                continue;
            }

            RecordQueryParser::validateFieldName($field);

            // Missing values last, in BOTH directions, and the same way on all four
            // engines. NULLS LAST is PostgreSQL-only -- the compatibility harness
            // produced SQLSTATE 42000 with it on the MySQL family and the syntax error
            // was misread as a semantic mismatch. `(expr IS NULL) ASC` is the portable
            // form: false sorts before true everywhere, so present values come first
            // whichever way the real sort key runs, which is what pins the missing group
            // behind the data instead of flipping with it.
            foreach ($this->sortKeys($field, $collection) as $key) {
                $builder->orderByRaw("({$key['expr']} IS NULL) ASC");
                $builder->orderByRaw("{$key['expr']} {$direction}");
            }
        }

        // The tiebreaker belongs here, not in the cursor path.
        //
        // It used to be appended only by executeCursorQuery, so an unpaginated or
        // offset-paginated query left equal sort keys in whatever order the engine
        // returned them. With four records sharing a value, `limit 2` answered [5, 2]
        // while the full ordering was [5, 1, 2, 3, 4] -- the first page and the cursor
        // page disagreed about what "the first two" meant, and record 1 was skipped by a
        // walk that reported no error. Ties need a total order on every path, or the
        // comparator has nothing stable to compare against.
        if (! $sortsOnId) {
            $builder->orderBy('id', $this->primaryOrderDirection($orders));
        }
    }

    /**
     * A numeric expression that yields NULL for anything that is not a stored JSON number.
     *
     * The cast is placed inside a CASE so it is never reached for an ineligible value,
     * rather than guarded by an AND. SQL does not promise the order in which AND operands
     * are evaluated, so `jsonb_typeof(...) = 'number' AND (...)::numeric > 5` can still
     * cast the row the guard was meant to protect, depending on the plan. CASE does
     * promise it: a branch that is not selected is not evaluated.
     *
     * NULL is the right result for an ineligible value because every comparison against
     * NULL is unknown, so the row simply does not match -- no error, and no silent zero.
     *
     * The three engines need three different type tests:
     *
     *   PostgreSQL  jsonb_typeof(data->'n') = 'number'
     *   MySQL       JSON_TYPE(...) returns INTEGER, DOUBLE or DECIMAL
     *   MariaDB     the same names, but its JSON is LONGTEXT, so the value still has to
     *               be unquoted before it can be cast
     *
     * This is what the DB-COMPAT-02 matrix measured: PostgreSQL raised 22P02 and lost the
     * whole result set, MariaDB read "not-a-number" as 0 (gt_negative=3, eq_zero=1), and
     * MySQL matched the malformed row at every threshold.
     */
    protected function jsonNumericExpression(string $field): string
    {
        $driver = Record::query()->getConnection()->getDriverName();

        if ($driver === 'pgsql') {
            $json = $this->jsonPathAsJson($field);
            $text = $this->jsonPathExpression($field);

            return "(CASE WHEN jsonb_typeof({$json}) = 'number' THEN ({$text})::numeric END)";
        }

        $json = $this->jsonPathExpression($field);

        // UNSIGNED INTEGER belongs in this list.
        //
        // MySQL reports a large positive JSON integer as UNSIGNED INTEGER, not INTEGER,
        // so omitting it sent every such row down the ELSE branch to NULL and silently
        // dropped it from the result -- 9007199254740992, 9007199254740993 and the int64
        // maximum all vanished on MySQL while MariaDB, which reports INTEGER, kept them.
        // Run 41574261041 read every stage separately and found storage, extraction, the
        // cast, the PHP operand and both bindings exact on MySQL, which left the type
        // name as the only candidate. The earlier guess that DECIMAL(65,10) was too
        // narrow was wrong: scale 10 of 65 digits leaves 35 integral digits and those
        // values need nineteen.
        //
        // Scale 30 rather than 10 is an approved experiment, not a settled contract. At
        // scale 10 a stored 0.00000000001 rounded to zero, so it was neither greater than
        // nor less than zero and disappeared from both sides of a range query. Scale 30
        // fixes the cases measured so far; it does not make precision unlimited, and
        // 65 digits still bound the whole representation to 35 integral digits.
        return "(CASE WHEN JSON_TYPE({$json}) IN ('INTEGER', 'UNSIGNED INTEGER', 'DOUBLE', 'DECIMAL') "
            ."THEN CAST(JSON_UNQUOTE({$json}) AS DECIMAL(65,30)) END)";
    }

    /**
     * The JSON-typed path, keeping the value as JSON rather than rendering it as text.
     *
     * jsonb_typeof needs this: data->>'n' has already thrown the type away.
     */
    protected function jsonPathAsJson(string $field): string
    {
        if (Record::query()->getConnection()->getDriverName() !== 'pgsql') {
            return $this->jsonPathExpression($field);
        }

        $parts = array_map(
            fn (string $p): string => "'".str_replace("'", "''", $p)."'",
            explode('.', $field),
        );

        return 'data'.implode('', array_map(static fn (string $p): string => "->{$p}", $parts));
    }

    /**
     * The ordered sort keys for a JSON field, as SQL expressions.
     *
     * One source of truth: the ORDER BY and the cursor comparator both build from this
     * list, so they cannot disagree about what the sort is. That is the whole reason it
     * is a list rather than a string -- the previous comparator re-derived its own
     * expression from the cursor payload's PHP type, which meant the boundary moved
     * whenever a page happened to start on a row of a different type.
     *
     * Three cases, decided by the collection's declared schema and never by a value:
     *
     *   number / integer   one numeric key. Anything that is not a stored JSON number
     *                      yields NULL and joins the missing group.
     *   any other declared text ordering, unchanged. "10" before "2" is correct for a
     *   type               string, and this change must not touch it.
     *   undeclared         numeric key, then text key. A collection is only schemaless
     *                      until someone stores something, and `strict` is off by
     *                      default, so an undeclared field genuinely holds mixed data:
     *                      numbers sort numerically first, then the remaining values
     *                      sort as text, then missing. Sorting the whole thing as text
     *                      is what produced C4's `10, 2, 9`, and sorting it all
     *                      numerically would collapse every string into one group.
     *
     * @return array<int, array{expr: string, numeric: bool}>
     */
    protected function sortKeys(string $field, Collection $collection): array
    {
        $type = $this->declaredFieldType($field, $collection);

        $numeric = ['expr' => $this->jsonNumericExpression($field), 'numeric' => true];
        $text = ['expr' => $this->jsonExtract($field), 'numeric' => false];

        if (in_array($type, ['number', 'integer'], true)) {
            return [$numeric];
        }

        return $type !== null ? [$text] : [$numeric, $text];
    }

    /**
     * The type the collection's schema declares for this field, or null if it declares
     * none. Read from the schema only -- never from a stored value and never from the
     * cursor.
     *
     * `number` and `integer` are the schema's two numeric types;
     * SchemaIndexManager::indexExpression() already treats them as the numeric pair, so
     * an index built for such a field is the index this ordering can use.
     */
    protected function declaredFieldType(string $field, Collection $collection): ?string
    {
        $schema = $collection->schema;
        $fields = is_array($schema) ? ($schema['fields'] ?? null) : null;

        if (! is_array($fields)) {
            return null;
        }

        foreach ($fields as $declared) {
            if (is_array($declared) && ($declared['name'] ?? null) === $field) {
                $type = $declared['type'] ?? null;

                return is_string($type) ? $type : null;
            }
        }

        return null;
    }

    /**
     * The cursor's value for one sort key, derived from the single raw value the token
     * carries.
     *
     * Each key is a deterministic function of the stored value, so one payload field
     * still reconstructs the whole tuple and the cursor format is unchanged.
     *
     * A numeric key takes the number or nothing: `(float) "abc"` is 0.0, which would put
     * the page boundary in the middle of the real values and drop every row between zero
     * and the one the caller was actually on.
     */
    protected function sortKeyValue(array $key, mixed $value): mixed
    {
        if ($key['numeric']) {
            return is_int($value) || is_float($value) ? $value : null;
        }

        return $value === null ? null : (string) $value;
    }

    /**
     * Get a driver-appropriate JSON extraction expression.
     * Supports nested fields: author.name -> data->'author'->>'name'
     *
     * @param  bool  $forNumericComparison  When true, cast to numeric for PostgreSQL (avoids lexicographic comparison).
     */
    protected function jsonExtract(string $field, bool $forNumericComparison = false): string
    {
        $path = $this->jsonPathExpression($field);
        $driver = Record::query()->getConnection()->getDriverName();

        if ($driver === 'pgsql') {
            return $forNumericComparison ? "({$path})::numeric" : $path;
        }

        return $path;
    }

    /**
     * Build JSON path expression for nested fields. Supports: author.name, address.city.
     */
    protected function jsonPathExpression(string $field): string
    {
        $driver = Record::query()->getConnection()->getDriverName();

        if ($driver === 'pgsql') {
            $parts = explode('.', $field);
            $parts = array_map(fn (string $p) => "'".str_replace("'", "''", $p)."'", $parts);
            if (count($parts) === 1) {
                return "data->>{$parts[0]}";
            }
            $chain = 'data';
            foreach (array_slice($parts, 0, -1) as $p) {
                $chain .= "->{$p}";
            }

            return "{$chain}->>{$parts[array_key_last($parts)]}";
        }

        return "json_extract(data, '\$.{$field}')";
    }

    protected function normalizeOrderField(string $field): string
    {
        return match ($field) {
            'createdAt' => 'created_at',
            'updatedAt' => 'updated_at',
            default => $field,
        };
    }

    protected function normalizeCursorValue(string $field, mixed $value): mixed
    {
        return match ($field) {
            'created_at', 'updated_at' => Carbon::parse((string) $value)->format('Y-m-d H:i:s'),
            default => $value,
        };
    }

    protected function cursorValueFromRecord(Record $record, string $primaryField): mixed
    {
        if (in_array($primaryField, self::ALLOWED_TABLE_COLUMNS, true)) {
            $value = $record->getAttribute($primaryField);

            return $value instanceof Carbon ? $value->toISOString() : $value;
        }

        return data_get($record->data, $primaryField);
    }

    /**
     * The keyset predicate, built from the same sort keys as the ORDER BY.
     *
     * Lexicographic over the key tuple and then the id: a row is after the cursor when
     * some key is after the cursor's value for it and every earlier key is equal, or
     * every key is equal and the id is after.
     *
     * The missing group has to appear in it explicitly. With missing values last, the
     * rows after a present value are "every later present value, and then every missing
     * one"; the rows after a missing value are only later missing ones. A comparison on
     * the value alone answers neither, because every comparison against NULL is unknown
     * and those rows then match no branch at all -- which is how a walk silently stops
     * short of the missing tail.
     *
     * @param  bool  $forward  true when paging in the sort's own direction ('after')
     */
    protected function applyCursorConstraint(
        Builder $builder,
        string $primaryField,
        mixed $cursorValue,
        int $cursorId,
        string $operator,
        ?Collection $collection = null,
        bool $forward = true,
    ): void {
        if (in_array($primaryField, self::ALLOWED_TABLE_COLUMNS, true) || $collection === null) {
            $builder->where(function (Builder $q) use ($primaryField, $cursorValue, $cursorId, $operator): void {
                $q->where($primaryField, $operator, $cursorValue)
                    ->orWhere(function (Builder $q2) use ($primaryField, $cursorValue, $cursorId, $operator): void {
                        $q2->where($primaryField, '=', $cursorValue)
                            ->where('id', $operator, $cursorId);
                    });
            });

            return;
        }

        $keys = $this->sortKeys($primaryField, $collection);

        $builder->where(function (Builder $outer) use ($keys, $cursorValue, $cursorId, $operator, $forward): void {
            foreach ($keys as $i => $key) {
                $value = $this->sortKeyValue($key, $cursorValue);

                // Forward past a missing value there is nothing further on this key --
                // the group is last -- so the branch would be empty. Skipping it is not
                // an optimisation; emitting `k > NULL` would match nothing and quietly
                // truncate the walk.
                if ($forward && $value === null) {
                    continue;
                }

                $outer->orWhere(function (Builder $q) use ($keys, $i, $key, $value, $cursorValue, $operator, $forward): void {
                    for ($j = 0; $j < $i; $j++) {
                        $this->whereSortKeyEquals($q, $keys[$j], $this->sortKeyValue($keys[$j], $cursorValue));
                    }

                    $this->whereSortKeyBeyond($q, $key, $value, $operator, $forward);
                });
            }

            // Every key equal: the id settles it, and it is the only thing that can.
            $outer->orWhere(function (Builder $q) use ($keys, $cursorValue, $cursorId, $operator): void {
                foreach ($keys as $key) {
                    $this->whereSortKeyEquals($q, $key, $this->sortKeyValue($key, $cursorValue));
                }

                $q->where('id', $operator, $cursorId);
            });
        });
    }

    /**
     * @param  array{expr: string, numeric: bool}  $key
     */
    protected function whereSortKeyEquals(Builder $builder, array $key, mixed $value): void
    {
        if ($value === null) {
            $builder->whereRaw("{$key['expr']} IS NULL");

            return;
        }

        $builder->whereRaw("{$key['expr']} = ?", [$value]);
    }

    /**
     * Rows strictly past the cursor on one key, with the missing group in its place.
     *
     * @param  array{expr: string, numeric: bool}  $key
     */
    protected function whereSortKeyBeyond(Builder $builder, array $key, mixed $value, string $operator, bool $forward): void
    {
        if (! $forward) {
            // Going back, the missing group is behind us: from inside it every present
            // value is earlier, and from a present value only earlier present values are.
            $value === null
                ? $builder->whereRaw("{$key['expr']} IS NOT NULL")
                : $builder->whereRaw("({$key['expr']} IS NOT NULL AND {$key['expr']} {$operator} ?)", [$value]);

            return;
        }

        $builder->whereRaw(
            "(({$key['expr']} IS NOT NULL AND {$key['expr']} {$operator} ?) OR {$key['expr']} IS NULL)",
            [$value],
        );
    }
}
