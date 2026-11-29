<?php

namespace App\Support\Query;

use App\Support\Database\Dialect\DialectResolver;
use App\Support\Database\Dialect\QueryErrorKind;
use App\Support\Database\Dialect\SqlDialect;
use App\Support\Query\Regex\InvalidPortableRegex;
use App\Support\Query\Regex\PortableRegex;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

class RecordQueryBuilder
{
    protected const ALLOWED_TABLE_COLUMNS = ['id', 'created_at', 'updated_at'];

    /** REL-04C: the two answers to a cursor that cannot be used, under `errors.cursor`. */
    public const CURSOR_INVALID = 'The cursor is not a valid cursor token.';

    public const CURSOR_MISMATCH = 'The cursor does not match the order of this query.';

    /** O24: the answer to a NUL character in a query value, under `errors.where`. */
    public const NUL_IN_WHERE = 'Query values may not contain the NUL character (U+0000).';

    /** True while a read carrying `$regex` runs; afterRegexStatement() checks only then. */
    protected bool $regexRead = false;

    /**
     * Build a query from a QueryDTO without executing. Used for EXPLAIN / DevTools.
     */
    public function buildForExplain(Collection $collection, QueryDTO $query): Builder
    {
        self::refuseNulCharacters($query->conditions);

        $builder = Record::query()->where('collection_id', $collection->id);
        $this->applyConditions($builder, $query->conditions);
        $this->applyOrdering($builder, $query->orders, $collection);

        return $builder;
    }

    /**
     * Build and execute a query from a QueryDTO, returning paginated results.
     * Supports both offset and cursor-based pagination.
     *
     * REL-03: with a read scope the record ACL is part of the WHERE clause, so the count,
     * the offset window and the rows a cursor is built from are all authorized rows, and
     * the result says so with `acl_scoped`. Without one the result is the raw match set,
     * for callers that apply no ACL.
     *
     * @return array{items: \Illuminate\Database\Eloquent\Collection, total: int|null, next_cursor?: string|null, prev_cursor?: string|null, acl_scoped?: bool}
     */
    public function execute(Collection $collection, QueryDTO $query, ?RecordReadScope $scope = null): array
    {
        self::refuseNulCharacters($query->conditions);

        // REL-04C: the cursor is read before anything runs, so an unusable one is refused
        // with a 422 rather than costing a count -- or quietly answering page one.
        $decoded = $this->decodeCursor($query->cursor, $this->primaryOrderField($query->orders));

        if (! self::usesRegex($query->conditions)) {
            return $this->run($collection, $query, $scope, $decoded);
        }

        $this->regexRead = true;

        try {
            return $this->boundedRegexRead($query->conditions, fn (): array => $this->run($collection, $query, $scope, $decoded));
        } finally {
            $this->regexRead = false;
        }
    }

    /**
     * C2: after each statement of a `$regex` read, let the engine raise what it only warned
     * about (MariaDB's PCRE2 match limit), inside boundedRegexRead(), so it is classified and
     * answered 422 like a timeout rather than read as "no match".
     */
    protected function afterRegexStatement(): void
    {
        if ($this->regexRead) {
            $this->dialect()->regex()->raiseSuppressedFailure(Record::query()->getConnection());
        }
    }

    /**
     * REL-09B: a read carrying `$regex` runs under statement_timeout, scoped to its own
     * transaction (a savepoint when one is already open), so the limit covers the count and
     * the page and cannot reach any later statement on the connection. Stored values are
     * not bounded in size, so this -- not the pattern checks in RecordQueryParser -- is what
     * bounds the work. The limit and its scoping are the dialect's (SessionSql); an engine
     * whose limit has not landed yet (Capabilities::$statementTimeout) reads unbounded, as
     * before.
     *
     * A timeout and a pattern the engine rejects answer 422 under `where`; neither carries
     * the SQL.
     *
     * @param  array<int, mixed>  $conditions
     * @param  callable(): array<string, mixed>  $read
     * @return array<string, mixed>
     */
    protected function boundedRegexRead(array $conditions, callable $read): array
    {
        $dialect = $this->dialect();

        if (! $dialect->capabilities()->statementTimeout) {
            return $read();
        }

        $timeout = max(1, (int) config('mozia.query.regex.timeout_ms', 2000));

        try {
            return $dialect->session()->withStatementTimeout($timeout, $read);
        } catch (QueryException $e) {
            $message = match ($dialect->errors()->classify($e)) {
                QueryErrorKind::StatementTimeout => 'The $regex query exceeded its time limit. Use a simpler pattern or narrow the filter.',
                QueryErrorKind::InvalidRegex => 'Invalid regex pattern for '.(self::regexFieldIn($conditions) ?? 'this field').'.',
                default => null,
            };

            if ($message === null) {
                throw $e;
            }

            throw ValidationException::withMessages(['where' => [$message]]);
        }
    }

    /**
     * The first data field a `$regex` applies to, anywhere in the conditions.
     *
     * @param  array<int, mixed>  $conditions
     */
    protected static function regexFieldIn(array $conditions): ?string
    {
        foreach ($conditions as $condition) {
            if (! is_array($condition)) {
                continue;
            }

            if (isset($condition['logic'])) {
                $field = self::regexFieldIn($condition['conditions'] ?? []);
            } else {
                $field = ($condition['operator'] ?? null) === Operators::Regex ? (string) $condition['field'] : null;
            }

            if ($field !== null) {
                return $field;
            }
        }

        return null;
    }

    /** @param  array<int, mixed>  $conditions */
    protected static function usesRegex(array $conditions): bool
    {
        return self::regexFieldIn($conditions) !== null;
    }

    /**
     * @param  array{id: int, field: string, value: mixed}|null  $decoded  from decodeCursor()
     * @return array<string, mixed>
     */
    protected function run(Collection $collection, QueryDTO $query, ?RecordReadScope $scope, ?array $decoded): array
    {
        $builder = Record::query()->where('collection_id', $collection->id);

        $this->applyConditions($builder, $query->conditions);

        $scope?->apply($builder);
        $scoped = $scope !== null ? ['acl_scoped' => true] : [];

        $total = $query->includeTotal ? $builder->count() : null;
        if ($query->includeTotal) {
            $this->afterRegexStatement();
        }

        if ($query->usesKeyset()) {
            return [...$this->executeCursorQuery($builder, $query, $total, $collection, $decoded), ...$scoped];
        }

        $this->applyOrdering($builder, $query->orders, $collection);

        $items = $builder
            ->skip($query->skip)
            ->take($query->limit)
            ->get();
        $this->afterRegexStatement();

        return ['items' => $items, 'total' => $total, ...$scoped];
    }

    /**
     * Execute a cursor-based paginated query: a page after a cursor, the page before one,
     * or -- with no cursor -- the first page.
     *
     * REL-04: a `before` page is read nearest-first. It used to keep the forward ORDER BY
     * and take the first rows that sort before the cursor, which are the first rows of the
     * whole result: "the page before page 3" was page 1. Now the ORDER BY is reversed, the
     * nearest limit+1 rows are taken, and the page is put back in display order. The extra
     * row says whether anything lies further back, so prev_cursor is null at the start.
     *
     * @param  array{id: int, field: string, value: mixed}|null  $decoded  from decodeCursor()
     * @return array{items: \Illuminate\Database\Eloquent\Collection, total: int|null, next_cursor: string|null, prev_cursor: string|null}
     */
    protected function executeCursorQuery(Builder $builder, QueryDTO $query, ?int $total, Collection $collection, ?array $decoded): array
    {
        $primaryOrderField = $this->primaryOrderField($query->orders);
        $orderDirection = $this->primaryOrderDirection($query->orders);

        // Without a usable cursor this is a first page, whichever direction was asked for.
        $forward = ! $decoded || $query->cursorDirection === 'after';

        if ($decoded) {
            $operator = $forward
                ? ($orderDirection === 'desc' ? '<' : '>')
                : ($orderDirection === 'desc' ? '>' : '<');

            $this->applyCursorConstraint(
                $builder, $primaryOrderField, $decoded['value'], $decoded['id'], $operator,
                $collection, $forward,
            );
        }

        // applyOrdering appends the id tiebreaker itself, so the ORDER BY here is
        // identical to the unpaginated one by construction -- or its exact reverse.
        $this->applyOrdering($builder, $query->orders, $collection, reverse: ! $forward);

        $items = $builder->take($query->limit + 1)->get();
        $this->afterRegexStatement();

        $hasMore = $items->count() > $query->limit;
        if ($hasMore) {
            $items = $items->slice(0, $query->limit)->values();
        }

        if (! $forward) {
            $items = $items->reverse()->values();
        }

        // Forward, more rows ahead is what $hasMore measured and a cursor means something
        // lies behind. Backward it is the other way round: the cursor's own row lies ahead.
        $moreAhead = $forward ? $hasMore : true;
        $moreBehind = $forward ? (bool) $decoded : $hasMore;

        $nextCursor = $moreAhead && $items->isNotEmpty()
            ? $this->encodeCursor($items->last(), $primaryOrderField)
            : null;

        $prevCursor = $moreBehind && $items->isNotEmpty()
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
     * The position a cursor names, or null when there is no cursor.
     *
     * A token is client input. REL-04C: one that cannot name a position in THIS query is
     * refused with a 422 -- CURSOR_INVALID when it is not a token this API issues,
     * CURSOR_MISMATCH when it is one but for another order. It used to be ignored, so the
     * request answered page one and a client that changed `order` mid-walk looped there
     * without an error; the shapes that reached a cast or a binding answered 500.
     *
     * Accepted, as issued: {id, field, value} with `value` null or a scalar (a timestamp
     * as a parseable string, an id as an integer), and the legacy {id, created_at} on the
     * default order. A numeric-string id is accepted as the integer it names.
     *
     * Not detectable without a different token: a changed sort DIRECTION on the same
     * field, a changed `where`, or a token from another collection. The token carries none
     * of those, so it is applied as the position it names -- which only ever bounds a
     * result the caller is authorized to read.
     *
     * @return array{id: int, field: string, value: mixed}|null
     *
     * @throws ValidationException
     */
    protected function decodeCursor(?string $cursor, string $primaryField): ?array
    {
        if ($cursor === null) {
            return null;
        }

        $json = base64_decode($cursor, true);
        $data = $json === false ? null : json_decode($json, true);

        if (! is_array($data) || ! self::isCursorId($data['id'] ?? null)) {
            throw self::cursorError(self::CURSOR_INVALID);
        }

        // array_key_exists, not isset: a null sort value is a legitimate cursor position
        // now that missing values sort into their own group. isset() is false for null,
        // so the token was silently discarded, no keyset constraint was applied, and the
        // next page restarted from the first record -- a walk that never terminated
        // rather than one that stopped early.
        if (array_key_exists('field', $data)) {
            if (! is_string($data['field']) || ! array_key_exists('value', $data)) {
                throw self::cursorError(self::CURSOR_INVALID);
            }

            $field = $this->normalizeOrderField($data['field']);
            $raw = $data['value'];
        } elseif (array_key_exists('created_at', $data)) {
            $field = 'created_at';
            $raw = $data['created_at'];
        } else {
            throw self::cursorError(self::CURSOR_INVALID);
        }

        if ($field !== $primaryField) {
            throw self::cursorError(self::CURSOR_MISMATCH);
        }

        // O24: a token this API issues never carries NUL (record strings cannot hold it),
        // and binding one is a PostgreSQL 500.
        if (($raw !== null && ! is_scalar($raw)) || (is_string($raw) && str_contains($raw, "\0"))) {
            throw self::cursorError(self::CURSOR_INVALID);
        }

        if ($field === 'id' && ! self::isCursorId($raw)) {
            throw self::cursorError(self::CURSOR_INVALID);
        }

        if (in_array($field, ['created_at', 'updated_at'], true) && ! is_string($raw)) {
            throw self::cursorError(self::CURSOR_INVALID);
        }

        $value = $this->normalizeCursorValue($field, $field === 'id' ? (int) $raw : $raw);

        // false means an unreadable timestamp, and only for a timestamp: on a data field
        // false is the cursor value of a stored boolean (F-1), which this check refused as
        // CURSOR_INVALID, so a walk ordered by a field holding `false` stopped there.
        if ($value === false && in_array($field, ['created_at', 'updated_at'], true)) {
            throw self::cursorError(self::CURSOR_INVALID);
        }

        return [
            'id' => (int) $data['id'],
            'field' => $field,
            // The raw value, exactly as the record held it. Each sort key derives its own
            // view of it through sortKeyValue(), so normalising here would throw away what
            // the text key needs on an undeclared field.
            'value' => $value,
        ];
    }

    /**
     * O24: a string operand holding U+0000 is refused with a 422 before any SQL.
     *
     * PostgreSQL cannot carry NUL in text: binding one raised SQLSTATE 22021 and answered
     * 500. The MySQL family would accept it, so it is refused on every engine alike. No
     * result is lost: record strings cannot hold NUL either, so such an operand could only
     * ever match by being unequal to everything.
     *
     * @param  array<int, mixed>  $conditions
     *
     * @throws ValidationException
     */
    protected static function refuseNulCharacters(array $conditions): void
    {
        array_walk_recursive($conditions, static function (mixed $value): void {
            if (is_string($value) && str_contains($value, "\0")) {
                throw ValidationException::withMessages(['where' => [self::NUL_IN_WHERE]]);
            }
        });
    }

    protected static function isCursorId(mixed $id): bool
    {
        return is_int($id) || (is_string($id) && $id !== '' && ctype_digit($id));
    }

    protected static function cursorError(string $message): ValidationException
    {
        return ValidationException::withMessages(['cursor' => [$message]]);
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
            // C7.2: RecordQueryParser refuses this; a caller that builds a QueryDTO itself
            // gets the same refusal instead of `REGEXP` reaching PostgreSQL as a 42601.
            Operators::Regex => throw ValidationException::withMessages([
                'where' => ["\$regex is not supported on {$column}. It applies to record data fields only."],
            ]),
        };
    }

    protected function applyJsonCondition(Builder $builder, string $field, Operators $operator, mixed $value): void
    {
        // A numeric operand makes a numeric predicate. Range operators have always done
        // this; equality joins them because without it the engines compare in a numeric
        // context anyway -- `json_extract(...) = 0` matched a row storing the string
        // "not-a-number" on MariaDB, which is the eq_zero case in C3b.
        $numericOperand = is_int($value) || is_float($value);
        $isRange = in_array($operator, [Operators::Gt, Operators::Gte, Operators::Lt, Operators::Lte], true);
        $useNumeric = $numericOperand && $isRange;

        // C1 audit: a range operand that is neither a number nor a string used to reach the
        // raw extraction (`json_extract(...) > ?`). On MariaDB that is utf8mb4_bin text meeting
        // a parameter (1267); on PostgreSQL a boolean was `text > boolean` (42883) and an array
        // could not be bound, both 500; a null matched nothing. There is no order between a
        // stored value and true, null or a list, so the question is refused on every engine.
        if ($isRange && ! $numericOperand && ! is_string($value)) {
            throw ValidationException::withMessages([
                'where' => ["{$operator->value} for {$field} requires a number or a string."],
            ]);
        }

        $extract = $useNumeric
            ? $this->jsonNumericExpression($field)
            : $this->jsonExtract($field);
        $nullCheck = $this->jsonNullCheck($field);
        $missingCheck = $this->jsonKeyMissingCheck($field);
        $rangeExpr = $this->rangeExpression($field, $extract, $value, $useNumeric);
        // Q9: a number is bound as the engine's exact numeric, so it is compared with the
        // stored DECIMAL exactly; `?` on PostgreSQL.
        $operand = $useNumeric ? $this->dialect()->json()->numericOperand() : '?';

        match ($operator) {
            Operators::Eq => $this->applyEqCondition($builder, $field, $value),
            Operators::Ne => $this->applyNotEqualCondition($builder, $field, $value, $nullCheck),
            Operators::Gt => $builder->whereRaw("{$rangeExpr} > {$operand}", [$value]),
            Operators::Gte => $builder->whereRaw("{$rangeExpr} >= {$operand}", [$value]),
            Operators::Lt => $builder->whereRaw("{$rangeExpr} < {$operand}", [$value]),
            Operators::Lte => $builder->whereRaw("{$rangeExpr} <= {$operand}", [$value]),
            Operators::In => $this->applyInCondition($builder, $field, (array) $value),
            Operators::Nin => $this->applyNotInCondition($builder, $field, (array) $value, $nullCheck),
            Operators::Exists => $value
                ? $builder->whereRaw("NOT ({$missingCheck})")
                : $builder->whereRaw($missingCheck),
            // D3 (PGC-3): strings only. The operand used to be the text rendering, so a
            // number or a boolean matched by its digits or its spelling -- which differ
            // between engines (`1.50` against `1.5`, MariaDB's quoted text).
            Operators::Regex => $this->applyRegexCondition($builder, $this->jsonStringExpression($field), $value, $field),
        };
    }

    /**
     * FIX-QUERY-STRING-RANGE-01: a string range operand compares stored STRINGS only.
     *
     * The range operators read the raw text extraction, so a STRING operand was compared
     * against the rendered text of whatever was stored -- including arrays and objects.
     * Issue #22 item D1, measured on PostgreSQL 16:
     *
     *   {"v": {"$lt": "9"}}  ->  arr, obj, num10, str10
     *
     * `arr` is [1,2] and `obj` is {"a":1}. There is no reading of any contract under which
     * an array is less than the string "9"; their JSON rendering was simply being compared
     * lexically. A numeric operand was already guarded by FIX-NUMERIC-01a's expression; a
     * string operand had no guard at all.
     *
     * The guard is jsonStringExpression(), the same discrimination $eq has used since
     * FIX-QUERY-OPERATORS-01, so there is no second mechanism to keep in step.
     *
     * Lexical ordering between strings is deliberately kept. "10" < "9" still holds,
     * because these are strings and that is what comparing strings means. Which lexical
     * order is issue #22 item D2, answered by D4 in 1.2.0: byte order, the same on every
     * engine (JsonSql::stringComparisonValue()). Nothing becomes a numeric range.
     *
     * $regex keeps using $extract and is untouched; its own type eligibility is item C.
     */
    protected function rangeExpression(string $field, string $extract, mixed $value, bool $useNumeric): string
    {
        if ($useNumeric) {
            return $extract;
        }

        return is_string($value) ? $this->dialect()->json()->stringComparisonValue($field) : $extract;
    }

    /**
     * FIX-QUERY-C2: a JSON boolean is not the JSON string spelling the same word.
     *
     * Equality compared the extracted value as TEXT, and `true` and `"true"` both render
     * as the characters t-r-u-e once the type tag is gone. So `{"b": true}` matched a row
     * storing the string "true", and the reverse matched the boolean -- one query, two
     * different types, no error. DB-COMPAT-02 measured boolean_true_matched = 2 against a
     * contract of 1 on PostgreSQL 16, MariaDB 10.11 and MariaDB 11.4.
     *
     * MySQL 8.4 reported 1 and so appeared to pass, but by count alone: its JSON_EXTRACT
     * keeps the value JSON-typed, so comparing it to the characters 'true' coerces the
     * operand to the JSON string "true" and matches the STRING row -- the one record the
     * caller did not ask for. Passing for the wrong reason is why this is fixed on all
     * four engines rather than only the three that failed.
     *
     * The guard is the stored type, the same discrimination FIX-NUMERIC-01a uses for
     * numbers, so neither side of the pair can be reached by the other.
     */
    /**
     * FIX-QUERY-OPERATORS-01: one typed-equality predicate, shared by $eq, $ne, $in, $nin.
     *
     * Each of those four asks the same question -- does the stored value equal this
     * operand -- and each used to answer it its own way, so fixing $eq in FIX-QUERY-C2
     * left the other three wrong. Issue #17 measured what that cost:
     *
     *   {"b": {"$ne":  true}}   returned every record, including the boolean it excludes
     *   {"b": {"$in":  [true]}} returned nothing
     *   {"b": {"$nin": [true]}} excluded nothing
     *   {"n": "9"}              matched the stored NUMBER 9 as well as the string "9"
     *
     * The first three share a cause beyond type confusion: they bound the raw PHP bool,
     * which PDO sends as 1. The left side is the text `true`, so `'true' != '1'` is true
     * for every row and `'true' IN ('1')` is false for every row -- filters that look
     * applied and are not. Routing all four through one predicate makes that unrepresentable:
     * the operand is converted exactly once, where its type is decided.
     *
     * The predicate is built so it is never NULL for a present field. `expr IS NOT NULL AND
     * expr = ?` yields FALSE -- not unknown -- when the stored type is ineligible, which is
     * what $ne and $nin need: a stored boolean must NOT equal the string "true", so it must
     * be RETURNED by `$ne: "true"`. Written as a bare `expr = ?` the comparison would be
     * unknown, NOT unknown is unknown, and the row would vanish from both sides of the
     * question.
     *
     * @return array{0: string, 1: array<int, mixed>} SQL fragment and its bindings
     */
    protected function typedEqualityPredicate(string $field, mixed $value): array
    {
        if (is_bool($value)) {
            $expr = $this->jsonBooleanExpression($field);

            return ["({$expr} IS NOT NULL AND {$expr} = ?)", [$value ? 'true' : 'false']];
        }

        if (is_int($value) || is_float($value)) {
            // FIX-NUMERIC-01a's expression: NULL for anything not a stored JSON number,
            // so a numeric-looking string is ineligible rather than coerced.
            $expr = $this->jsonNumericExpression($field);
            $operand = $this->dialect()->json()->numericOperand();

            return ["({$expr} IS NOT NULL AND {$expr} = {$operand})", [$value]];
        }

        if (is_string($value)) {
            // FIX-QUERY-C5 / F-DB4-1: exact equality on every engine; on the MySQL family
            // the dialect compares bytes, so no collation (PAD SPACE, `_ci`) takes part.
            $equals = $this->dialect()->json()->stringEquals($this->jsonStringExpression($field), $value);

            return [$equals->sql, $equals->bindings];
        }

        if ($value === null) {
            // FIX-QUERY-NULL-MEMBERSHIP: a null ELEMENT means "stored as JSON null", the
            // same meaning FIX-QUERY-NULL-01 gave the null operand on $eq.
            //
            // Only inPredicate() reaches this branch: applyEqCondition() and
            // applyNotEqualCondition() short-circuit a null operand before calling here,
            // so adding it does not alter $eq or $ne.
            return [$this->jsonIsNullExpression($field), []];
        }

        // Anything else is an array or an object (every scalar and null is handled above).
        // C1 audit: this used to be `json_extract(...) = ?`, raw extraction text meeting a
        // parameter (1267 on MariaDB), with an array PDO cannot bind (500 on every engine).
        // Equality of whole containers is not part of the query language: refused.
        throw ValidationException::withMessages([
            'where' => ["Comparing {$field} with an array or an object is not supported; use \$in for a list of values."],
        ]);
    }

    /**
     * The stored value's text, but only when it really is a JSON string; NULL otherwise.
     *
     * The third member of the set beside jsonNumericExpression() and jsonBooleanExpression(),
     * and the one Issue #17 item 4 needed: without it a string operand reached a stored
     * number, because both render as the same characters once the type tag is gone.
     */
    protected function jsonStringExpression(string $field): string
    {
        return $this->dialect()->json()->stringValue($field);
    }

    protected function applyEqCondition(Builder $builder, string $field, mixed $value): void
    {
        if ($value === null) {
            // FIX-QUERY-NULL-01: `{"v": null}` means "stored as JSON null".
            //
            // A missing key makes the type test NULL, not false, so the row is simply not
            // matched -- which is the approved contract: missing is false for $eq: null.
            $builder->whereRaw($this->jsonIsNullExpression($field));

            return;
        }

        [$sql, $bindings] = $this->typedEqualityPredicate($field, $value);

        $builder->whereRaw($sql, $bindings);
    }

    /**
     * A null or missing field still satisfies $ne.
     *
     * That is deliberate and unchanged. $ne reads jsonNullCheck() -- the TEXT path, under
     * which a JSON null and a missing key are one state -- while $exists reads
     * jsonKeyMissingCheck() and tells them apart. The codebase therefore holds two answers
     * to "is this field null or missing", each correct for its own operator. Changing $ne
     * here would be a third semantics decision wearing a type-discrimination label.
     */
    protected function applyNotEqualCondition(
        Builder $builder,
        string $field,
        mixed $value,
        string $nullCheck,
    ): void {
        if ($value === null) {
            // FIX-QUERY-NULL-01: true only for a field PRESENT and not JSON null.
            //
            // This is the one place the explicit null operand departs from how $ne treats
            // a missing field everywhere else. For every other operand a missing field
            // satisfies $ne, via $nullCheck -- that is unchanged and deliberately so. For
            // the null operand the approved contract is that missing is FALSE on both
            // sides: a field that is not there is neither equal to null nor unequal to it,
            // and `$exists: false` is the question that asks about absence.
            //
            // The missing conjunct is evaluated first and is already false for an absent
            // key, so the NULL that the type test yields there cannot leak into the result.
            $missing = $this->jsonKeyMissingCheck($field);
            $isNull = $this->jsonIsNullExpression($field);

            $builder->whereRaw("(NOT {$missing} AND NOT {$isNull})");

            return;
        }

        [$sql, $bindings] = $this->typedEqualityPredicate($field, $value);

        $builder->whereRaw("({$nullCheck} OR NOT {$sql})", $bindings);
    }

    /**
     * @param  array<int, mixed>  $values
     * @return array{0: string, 1: array<int, mixed>}
     */
    protected function inPredicate(string $field, array $values): array
    {
        if ($values === []) {
            // An empty list matches nothing, and must say so in SQL rather than produce
            // `IN ()`, which is a syntax error on every engine here.
            return ['(1 = 0)', []];
        }

        $parts = [];
        $bindings = [];

        // Per ELEMENT, not per list: `$in: [true, "true", 9, "9"]` is four different
        // questions, and the old single IN list forced them all through one text
        // comparison. Each element is discriminated by its own PHP type.
        foreach ($values as $value) {
            [$sql, $valueBindings] = $this->typedEqualityPredicate($field, $value);
            $parts[] = $sql;
            $bindings = array_merge($bindings, $valueBindings);
        }

        return ['('.implode(' OR ', $parts).')', $bindings];
    }

    /** @param  array<int, mixed>  $values */
    protected function applyInCondition(Builder $builder, string $field, array $values): void
    {
        [$sql, $bindings] = $this->inPredicate($field, array_values($values));

        $builder->whereRaw($sql, $bindings);
    }

    /**
     * @param  array<int, mixed>  $values
     *
     * As with $ne, a null or missing field satisfies $nin, unchanged.
     */
    protected function applyNotInCondition(
        Builder $builder,
        string $field,
        array $values,
        string $nullCheck,
    ): void {
        [$sql, $bindings] = $this->inPredicate($field, array_values($values));

        if (in_array(null, $values, true)) {
            // The list names null explicitly, so the caller has said something about the
            // null state and `$nullCheck` -- which lumps JSON null together with missing --
            // can no longer stand in for it. Excluding both, then re-admitting nothing,
            // mirrors `$ne: null`: a missing field is neither in the list nor out of it.
            //
            // Without this branch `$nullCheck` would return the very JSON-null record the
            // caller asked to exclude, which is the defect.
            $missing = $this->jsonKeyMissingCheck($field);

            $builder->whereRaw("(NOT {$missing} AND NOT {$sql})", $bindings);

            return;
        }

        // No null in the list: a null or missing field still satisfies $nin, unchanged.
        $builder->whereRaw("({$nullCheck} OR NOT {$sql})", $bindings);
    }

    /**
     * The stored value's text, but only when it really is a JSON boolean; NULL otherwise.
     *
     * Shaped like jsonNumericExpression(): the CASE guarantees the unquote is not reached
     * for an ineligible value, and NULL -- rather than a false -- is what keeps an
     * ineligible row out of the result without an error.
     */
    protected function jsonBooleanExpression(string $field): string
    {
        return $this->dialect()->json()->booleanValue($field);
    }

    /**
     * D3: the pattern is parsed into the portable subset and rendered for the engine; the
     * rendering is what is bound, never the caller's text. RecordQueryParser has already
     * refused anything outside the subset with its reason; a QueryDTO built without the
     * parser is held to the same rule here.
     */
    protected function applyRegexCondition(Builder $builder, string $expr, string $value, string $field): void
    {
        try {
            $regex = PortableRegex::parse($value);
        } catch (InvalidPortableRegex $e) {
            throw ValidationException::withMessages(['where' => ["\$regex for {$field} ".$e->getMessage()]]);
        }

        $sql = $this->dialect()->regex();

        $builder->whereRaw($sql->matches($expr), [$sql->render($regex)]);
    }

    /**
     * FIX-QUERY-C1: true only when the JSON key is ABSENT -- a stored JSON null is present.
     *
     * `$exists` asks whether the field is there, which is a different question from whether
     * its value is null. jsonNullCheck() cannot answer it on PostgreSQL because it reads the
     * TEXT path, and `data->>'s'` yields SQL NULL for a missing key and for a stored JSON
     * null alike. So a record holding `{"s": null}` was reported as not having the field,
     * and `$exists: true` returned 1 of 2 records -- the C1 contract failure, PostgreSQL
     * only. Measured: for `{"s": null}`, `data->>'s' IS NULL` is true while `data->'s' IS
     * NULL` is false; for `{"other": 1}` both are true.
     *
     * The JSON-typed path is the fix, and jsonPathAsJson() already is that path -- it was
     * added for FIX-NUMERIC-01a's jsonb_typeof guard, and off PostgreSQL it returns the
     * plain path expression, so the MySQL-family SQL here is byte-identical to what
     * jsonNullCheck() produced. MySQL and MariaDB already satisfied C1: their JSON_EXTRACT
     * returns a JSON null, which is not SQL NULL, so nothing needed changing there.
     *
     * This is deliberately a SEPARATE helper rather than a change to jsonNullCheck(), which
     * `$ne` also uses. `$ne` treats a null or missing field as satisfying the comparison;
     * switching that helper to key-presence would stop a JSON-null record satisfying `$ne`
     * and quietly ship an unrelated semantics change under a C1 heading.
     *
     * Not `data ? 's'`: PostgreSQL's jsonb existence operator is a literal question mark and
     * collides with PDO's positional placeholders. The `->` form avoids that entirely and
     * needs no escaping convention.
     */
    /**
     * FIX-QUERY-NULL-01: true only when the field is PRESENT and stored as JSON null.
     *
     * The three states -- present with a value, present and JSON null, missing -- had no
     * expression that could tell the middle one apart. jsonNullCheck() reads the TEXT path,
     * where a JSON null and a missing key are indistinguishable, and jsonKeyMissingCheck()
     * answers presence, not nullness.
     *
     * The obvious composition, "present AND text-null", is wrong off PostgreSQL. There
     * jsonPathAsJson() falls back to the plain path, so jsonKeyMissingCheck() and
     * jsonNullCheck() are the SAME expression on MySQL and MariaDB -- both false for a
     * stored JSON null, because JSON_EXTRACT returns a JSON null that is not SQL NULL. The
     * composition would have reported false on three of four engines while looking correct
     * on the reference one.
     *
     * So this asks the stored TYPE, the same discrimination jsonNumericExpression(),
     * jsonBooleanExpression() and jsonStringExpression() use:
     *
     *   PostgreSQL     jsonb_typeof(data->'v') = 'null'
     *   MySQL/MariaDB  JSON_TYPE(json_extract(...)) = 'NULL'
     *
     * For a missing key both type functions yield NULL, so the comparison is unknown and
     * the row does not match -- which is exactly the approved contract for a missing field.
     */
    protected function jsonIsNullExpression(string $field): string
    {
        return $this->dialect()->json()->isJsonNull($field);
    }

    protected function jsonKeyMissingCheck(string $field): string
    {
        return $this->dialect()->json()->keyMissing($field);
    }

    /**
     * Returns SQL expression that is true when the JSON path is null/missing.
     */
    protected function jsonNullCheck(string $field): string
    {
        return $this->dialect()->json()->textIsNull($field);
    }

    /**
     * @param  array<int, array{field: string, direction: 'asc'|'desc'}>  $orders
     * @param  bool  $reverse  the exact reverse of the order, for reading a page backwards
     */
    protected function applyOrdering(Builder $builder, array $orders, Collection $collection, bool $reverse = false): void
    {
        $flip = fn (string $direction): string => $reverse ? ($direction === 'asc' ? 'desc' : 'asc') : $direction;

        if (empty($orders)) {
            // REL-04 (#13): newest first, then the id. created_at has one-second
            // precision, so records written in the same second used to come back in
            // whatever order the engine chose, while the cursor comparator assumed
            // (created_at, id) -- a default walk could skip or repeat them. The id now
            // breaks the tie the same way here and in the comparator.
            $builder->orderBy('created_at', $flip('desc'))->orderBy('id', $flip('desc'));

            return;
        }

        $sortsOnId = false;

        foreach ($orders as $order) {
            $field = $this->normalizeOrderField($order['field']);
            $direction = $flip($order['direction']);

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
            //
            // Reversed, the missing group comes first instead: a backwards read starts
            // from the end of the order, and the end of the order is that group.
            foreach ($this->sortKeys($field, $collection) as $key) {
                $builder->orderByRaw("({$key['expr']} IS NULL) ".($reverse ? 'DESC' : 'ASC'));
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
            $builder->orderBy('id', $flip($this->primaryOrderDirection($orders)));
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
        return $this->dialect()->json()->numericValue($field);
    }

    /**
     * The JSON-typed path, keeping the value as JSON rather than rendering it as text.
     *
     * jsonb_typeof needs this: data->>'n' has already thrown the type away.
     */
    protected function jsonPathAsJson(string $field): string
    {
        return $this->dialect()->json()->jsonPath($field);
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
     * Two cases, decided by the collection's declared schema and never by a value:
     *
     *   number / integer   one numeric key. Anything that is not a stored JSON number
     *                      yields NULL and joins the missing group.
     *   anything else      numeric key, then text key (D4a). `strict` is off by
     *                      default, so a field holds whatever was stored, declared or
     *                      not: numbers sort numerically first, then strings and
     *                      booleans in byte order (D4), then missing. Sorting the whole
     *                      thing as text is what produced C4's `10, 2, 9`, and sorting
     *                      it all numerically would collapse every string into one
     *                      group. "10" before "2" still holds between strings.
     *
     * A declared text type used to get the text key alone, which was the rendering of
     * whatever was stored; under D4 the text key holds only strings and booleans, so a
     * number stored there needs the numeric key in front of it or it would sort as
     * missing. Arrays, objects and JSON null have neither key and sort with the missing
     * group (D4a): no engine renders them the same way, so no portable text order exists.
     *
     * `operand` is the placeholder the cursor comparator binds this key's value through.
     *
     * @return array<int, array{expr: string, numeric: bool, operand: string}>
     */
    protected function sortKeys(string $field, Collection $collection): array
    {
        $type = $this->declaredFieldType($field, $collection);
        $json = $this->dialect()->json();

        $numeric = ['expr' => $this->jsonNumericExpression($field), 'numeric' => true, 'operand' => $json->numericOperand()];
        $text = ['expr' => $json->textSortKey($field), 'numeric' => false, 'operand' => $json->textSortOperand()];

        if (in_array($type, ['number', 'integer'], true)) {
            return [$numeric];
        }

        return [$numeric, $text];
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
     *
     * The text key takes what textSortKey() holds for the same stored value: a string as
     * it is, a boolean as 'true' or 'false', and nothing for a number (D4a). F-1: a
     * boolean used to become "1" or "" through (string), while the key held 'true' and
     * 'false', so a walk ordered by a boolean field repeated or skipped rows at the page
     * edge; a number used to become its PHP rendering, which the key no longer holds.
     */
    protected function sortKeyValue(array $key, mixed $value): mixed
    {
        if ($key['numeric']) {
            return is_int($value) || is_float($value) ? $value : null;
        }

        return match (true) {
            is_string($value) => $value,
            is_bool($value) => $value ? 'true' : 'false',
            default => null,
        };
    }

    /**
     * Get a driver-appropriate JSON extraction expression.
     * Supports nested fields: author.name -> data->'author'->>'name'
     *
     * @param  bool  $forNumericComparison  When true, cast to numeric for PostgreSQL (avoids lexicographic comparison).
     */
    protected function jsonExtract(string $field, bool $forNumericComparison = false): string
    {
        $json = $this->dialect()->json();

        return $forNumericComparison ? $json->textAsNumeric($field) : $json->textPath($field);
    }

    /**
     * Build JSON path expression for nested fields. Supports: author.name, address.city.
     */
    protected function jsonPathExpression(string $field): string
    {
        return $this->dialect()->json()->textPath($field);
    }

    /**
     * The SQL dialect of the connection records are read on.
     */
    protected function dialect(): SqlDialect
    {
        return app(DialectResolver::class)->for(Record::query()->getConnection());
    }

    protected function normalizeOrderField(string $field): string
    {
        return match ($field) {
            'createdAt' => 'created_at',
            'updatedAt' => 'updated_at',
            default => $field,
        };
    }

    /**
     * The cursor's value as the comparator needs it, or false when a timestamp cannot be
     * read -- decodeCursor() then refuses the token rather than answering 500.
     */
    protected function normalizeCursorValue(string $field, mixed $value): mixed
    {
        if (! in_array($field, ['created_at', 'updated_at'], true)) {
            return $value;
        }

        try {
            return Carbon::parse((string) $value)->format('Y-m-d H:i:s');
        } catch (\Carbon\Exceptions\InvalidFormatException) {
            return false;
        }
    }

    protected function cursorValueFromRecord(Record $record, string $primaryField): mixed
    {
        if (in_array($primaryField, self::ALLOWED_TABLE_COLUMNS, true)) {
            $value = $record->getAttribute($primaryField);

            return $value instanceof Carbon ? $value->toISOString() : $value;
        }

        // D4a: an array or object has no sort key, so its position is the missing group
        // and the token carries null. Carrying the container itself made decodeCursor()
        // refuse the next page with CURSOR_INVALID whenever a page ended on one.
        $value = data_get($record->data, $primaryField);

        return is_array($value) ? null : $value;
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
     * @param  array{expr: string, numeric: bool, operand: string}  $key
     */
    protected function whereSortKeyEquals(Builder $builder, array $key, mixed $value): void
    {
        if ($value === null) {
            $builder->whereRaw("{$key['expr']} IS NULL");

            return;
        }

        $builder->whereRaw("{$key['expr']} = {$key['operand']}", [$value]);
    }

    /**
     * Rows strictly past the cursor on one key, with the missing group in its place.
     *
     * @param  array{expr: string, numeric: bool, operand: string}  $key
     */
    protected function whereSortKeyBeyond(Builder $builder, array $key, mixed $value, string $operator, bool $forward): void
    {
        $operand = $key['operand'];

        if (! $forward) {
            // Going back, the missing group is behind us: from inside it every present
            // value is earlier, and from a present value only earlier present values are.
            $value === null
                ? $builder->whereRaw("{$key['expr']} IS NOT NULL")
                : $builder->whereRaw("({$key['expr']} IS NOT NULL AND {$key['expr']} {$operator} {$operand})", [$value]);

            return;
        }

        $builder->whereRaw(
            "(({$key['expr']} IS NOT NULL AND {$key['expr']} {$operator} {$operand}) OR {$key['expr']} IS NULL)",
            [$value],
        );
    }
}
