<?php

namespace App\Support\Query;

use App\Support\Query\Regex\InvalidPortableRegex;
use App\Support\Query\Regex\PortableRegex;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class RecordQueryParser
{
    /** Table columns, under every name a query may use for them. None of them is text. */
    public const NON_TEXT_COLUMNS = ['id', 'created_at', 'updated_at', 'createdAt', 'updatedAt'];

    protected const MAX_LIMIT = 1000;

    protected const MAX_DEPTH = 5;

    protected const MAX_CONDITIONS = 100;

    /** Allowed field name pattern: alphanumeric, underscore, dot (for nested paths). Prevents SQL injection. */
    protected const FIELD_NAME_PATTERN = '/^[a-zA-Z0-9_]+(\.[a-zA-Z0-9_]+)*$/';

    /**
     * Parse where and order from arrays (e.g. for Realtime subscribe payload).
     *
     * @param  array<string, mixed>|null  $where
     *
     * @throws ValidationException
     */
    public function parseFromArray(?array $where = null, ?string $order = null): QueryDTO
    {
        $conditions = $where !== null && $where !== [] ? $this->parseWhereClause($where) : [];
        $orders = $order !== null && $order !== '' ? $this->parseOrder($order) : [];

        return new QueryDTO(conditions: $conditions, orders: $orders);
    }

    /**
     * Parse query parameters from a request into a QueryDTO.
     *
     * Supports:
     *  - ?where={"price":{"$gt":100},"category":"books"}  (Parse-style JSON)
     *  - ?where={"$or":[{"status":"active"},{"views":{"$gt":100}}]}  ($or, $and)
     *  - ?where={"author.name":"John"}  (nested JSON fields)
     *  - ?filter[field]=value  (legacy simple filters, treated as $eq)
     *  - ?order=-createdAt  (prefix - for desc)
     *  - ?limit=20&skip=10
     *  - ?cursor=...&cursorDirection=after  (snake_case aliases supported for compatibility)
     *  - ?includeTotal=false  (skip count query; snake_case alias supported for compatibility)
     *
     * @throws ValidationException
     */
    public function fromRequest(Request $request): QueryDTO
    {
        $conditions = [];

        $whereJson = $request->query('where');
        if (is_string($whereJson) && $whereJson !== '') {
            $where = json_decode($whereJson, true);
            if (! is_array($where)) {
                throw ValidationException::withMessages([
                    'where' => ['The where parameter must be valid JSON.'],
                ]);
            }
            $conditions = $this->parseWhereClause($where);
        }

        $filters = $request->query('filter');
        if (is_array($filters)) {
            foreach ($filters as $field => $value) {
                $field = (string) $field;
                $this->validateFieldName($field);
                $conditions[] = [
                    'field' => $field,
                    'operator' => Operators::Eq,
                    'value' => $value,
                ];
            }
        }

        $orderParam = $request->query('order');
        $orders = $this->parseOrder($orderParam);

        if (empty($orders)) {
            $legacySort = $request->query('sort');
            if (is_string($legacySort) && $legacySort !== '') {
                $orders = $this->parseLegacySort($legacySort);
            }
        }

        $limit = min(
            max((int) $request->query('limit', 20), 1),
            self::MAX_LIMIT,
        );

        $skip = max((int) ($request->query('skip') ?? $request->query('offset', 0)), 0);

        $cursor = $request->query('cursor');
        $cursorDirection = $request->query('cursorDirection', $request->query('cursor_direction', 'after'));
        if (! in_array($cursorDirection, ['after', 'before'], true)) {
            // REL-04C: an unknown direction used to become `after` silently, so a client
            // asking for the previous page received the next one.
            throw ValidationException::withMessages([
                'cursorDirection' => ['cursorDirection must be "after" or "before".'],
            ]);
        }

        $includeTotal = filter_var(
            $request->query('includeTotal', $request->query('include_total', true)),
            FILTER_VALIDATE_BOOLEAN,
            ['flags' => FILTER_NULL_ON_FAILURE],
        );
        if ($includeTotal === null) {
            $includeTotal = true;
        }

        if (is_string($cursor) && $cursor !== '') {
            if ($skip > 0) {
                throw ValidationException::withMessages([
                    'cursor' => ['Cursor pagination cannot be combined with skip or offset.'],
                ]);
            }

            $this->validateCursorOrdering($orders);
        }

        return new QueryDTO(
            conditions: $conditions,
            orders: $orders,
            limit: $limit,
            skip: $skip,
            cursor: is_string($cursor) && $cursor !== '' ? $cursor : null,
            cursorDirection: $cursorDirection,
            includeTotal: $includeTotal,
        );
    }

    /**
     * Parse the "where" clause from decoded JSON.
     * Supports $or, $and logical operators and nested conditions.
     *
     * @param  array<string, mixed>  $where
     * @return array<int, array{field: string, operator: Operators, value: mixed}|array{logic: 'or'|'and', conditions: array}>
     *
     * @throws ValidationException
     */
    protected function parseWhereClause(array $where, int $depth = 0, ?int &$conditionCount = null): array
    {
        $conditionCount ??= 0;

        if ($depth > self::MAX_DEPTH) {
            throw ValidationException::withMessages([
                'where' => ['Query nesting exceeds maximum depth.'],
            ]);
        }

        $conditions = [];

        if (isset($where['$or'])) {
            $orItems = $where['$or'];
            if (! is_array($orItems)) {
                throw ValidationException::withMessages([
                    'where' => ['$or must be an array of conditions.'],
                ]);
            }
            $nested = [];
            foreach ($orItems as $item) {
                if (! is_array($item)) {
                    throw ValidationException::withMessages([
                        'where' => ['Each $or condition must be an object.'],
                    ]);
                }
                $parsed = $this->parseWhereClause($item, $depth + 1, $conditionCount);
                if (count($parsed) === 1) {
                    $nested[] = $parsed[0];
                } elseif (! empty($parsed)) {
                    $nested[] = ['logic' => 'and', 'conditions' => $parsed];
                }
            }
            if (! empty($nested)) {
                $conditions[] = ['logic' => 'or', 'conditions' => $nested];
            }

            return $conditions;
        }

        if (isset($where['$and'])) {
            $andItems = $where['$and'];
            if (! is_array($andItems)) {
                throw ValidationException::withMessages([
                    'where' => ['$and must be an array of conditions.'],
                ]);
            }
            foreach ($andItems as $item) {
                if (! is_array($item)) {
                    throw ValidationException::withMessages([
                        'where' => ['Each $and condition must be an object.'],
                    ]);
                }
                $parsed = $this->parseWhereClause($item, $depth + 1, $conditionCount);
                $conditions = array_merge($conditions, $parsed);
            }

            return $conditions;
        }

        foreach ($where as $field => $constraint) {
            // PHP turns a numeric key such as "10" into the integer 10 when it decodes the
            // JSON, so `{"10": "ten"}` arrived with an int key and was skipped here: the
            // condition vanished and every record matched. Field names are strings (R6 makes
            // numeric names first-class, and validateFieldName() admits them).
            $field = (string) $field;

            if ($conditionCount >= self::MAX_CONDITIONS) {
                throw ValidationException::withMessages([
                    'where' => ['Too many conditions. Maximum '.self::MAX_CONDITIONS.' allowed.'],
                ]);
            }

            $this->validateFieldName($field);

            if (! is_array($constraint)) {
                $conditions[] = [
                    'field' => $field,
                    'operator' => Operators::Eq,
                    'value' => $constraint,
                ];
                $conditionCount++;

                continue;
            }

            $hasOperator = false;
            foreach ($constraint as $op => $value) {
                if (in_array($op, ['$or', '$and'], true)) {
                    throw ValidationException::withMessages([
                        'where' => ['$or and $and cannot be nested inside a field constraint.'],
                    ]);
                }
                $operator = Operators::tryFrom($op);
                if ($operator === null) {
                    throw ValidationException::withMessages([
                        'where' => ["Unknown operator: {$op}"],
                    ]);
                }

                $this->validateOperatorValue($operator, $value, $field);

                $conditions[] = [
                    'field' => $field,
                    'operator' => $operator,
                    'value' => $value,
                ];
                $conditionCount++;
                $hasOperator = true;
            }
        }

        return $conditions;
    }

    /**
     * Validate field name to prevent SQL injection. Allows only [a-zA-Z0-9_.].
     *
     * @throws ValidationException
     */
    public static function validateFieldName(string $field): void
    {
        if ($field === '' || preg_match(self::FIELD_NAME_PATTERN, $field) !== 1) {
            throw ValidationException::withMessages([
                'field' => ["Invalid field name: {$field}. Only alphanumeric characters, underscores, and dots are allowed."],
            ]);
        }
    }

    /**
     * @throws ValidationException
     */
    protected function validateOperatorValue(Operators $operator, mixed $value, string $field): void
    {
        match ($operator) {
            // R-4c-1: the DB-4c operand rules, here so that every caller of the parser --
            // the records listing, realtime subscribe and DevTools EXPLAIN -- refuses them
            // alike, with the same 422 under `errors.where`. RecordQueryBuilder keeps the
            // same checks for a QueryDTO built without the parser.
            Operators::Gt, Operators::Gte, Operators::Lt, Operators::Lte => ! (is_int($value) || is_float($value) || is_string($value))
                ? throw ValidationException::withMessages([
                    'where' => ["{$operator->value} for {$field} requires a number or a string."],
                ]) : null,
            Operators::Eq, Operators::Ne => is_array($value) ? throw self::containerOperand($field) : null,
            Operators::In, Operators::Nin => match (true) {
                ! is_array($value) => throw ValidationException::withMessages([
                    'where' => ["{$operator->value} for {$field} requires an array value."],
                ]),
                array_filter($value, 'is_array') !== [] => throw self::containerOperand($field),
                default => null,
            },
            Operators::Exists => ! is_bool($value) ? throw ValidationException::withMessages([
                'where' => ["\$exists for {$field} requires a boolean value."],
            ]) : null,
            Operators::Regex => match (true) {
                // C7.2: a regex on a non-text column is refused here, before it reaches an
                // engine. On PostgreSQL `id REGEXP ?` is a syntax error (42601) and the
                // request answered 500; the MySQL family accepted it.
                in_array($field, self::NON_TEXT_COLUMNS, true) => throw ValidationException::withMessages([
                    'where' => ["\$regex is not supported on {$field}. It applies to record data fields only."],
                ]),
                ! is_string($value) => throw ValidationException::withMessages([
                    'where' => ["Invalid regex pattern for {$field}."],
                ]),
                // REL-09B: refused before any SQL. The length cap bounds the pattern, not its
                // cost; backreferences are what made a 22-byte pattern hold a backend for
                // seconds. The time limit in RecordQueryBuilder bounds the rest.
                mb_strlen($value) > self::regexMaxLength() => throw ValidationException::withMessages([
                    'where' => ["\$regex for {$field} is limited to ".self::regexMaxLength().' characters.'],
                ]),
                // D3 (PGC-3): only the portable subset, which means the same on every engine.
                // Anything else -- backreferences included -- is refused with its reason.
                default => self::validatePortableRegex($value, $field),
            },
            default => null,
        };
    }

    /**
     * Parse legacy sort format: "created_at:desc" or "data.field:asc"
     *
     * @return array<int, array{field: string, direction: 'asc'|'desc'}>
     */
    protected function parseLegacySort(string $sort): array
    {
        $parts = explode(':', $sort, 2);
        $field = $parts[0];
        $direction = strtolower($parts[1] ?? 'asc') === 'desc' ? 'desc' : 'asc';

        if (str_starts_with($field, 'data.')) {
            $field = substr($field, 5);
        }

        $this->validateFieldName($field);

        return [['field' => $field, 'direction' => $direction]];
    }

    /**
     * Parse Parse-style order string: "-createdAt" → desc, "title" → asc.
     * Multiple fields can be comma-separated: "-createdAt,title"
     *
     * @return array<int, array{field: string, direction: 'asc'|'desc'}>
     */
    protected function parseOrder(mixed $order): array
    {
        if (! is_string($order) || $order === '') {
            return [];
        }

        $orders = [];
        foreach (explode(',', $order) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }

            if (str_starts_with($part, '-')) {
                $field = substr($part, 1);
                $direction = 'desc';
            } else {
                $field = $part;
                $direction = 'asc';
            }
            $this->validateFieldName($field);
            $orders[] = ['field' => $field, 'direction' => $direction];
        }

        return $orders;
    }

    /**
     * Cursor pagination supports the default created_at ordering or a single explicit order field.
     *
     * @param  array<int, array{field: string, direction: 'asc'|'desc'}>  $orders
     *
     * @throws ValidationException
     */
    protected function validateCursorOrdering(array $orders): void
    {
        if (count($orders) <= 1) {
            return;
        }

        throw ValidationException::withMessages([
            'cursor' => ['Cursor pagination currently supports a single explicit ordering field.'],
        ]);
    }

    /** The refusal RecordQueryBuilder gives an array or object equality operand (DB-4c). */
    protected static function containerOperand(string $field): ValidationException
    {
        return ValidationException::withMessages([
            'where' => ["Comparing {$field} with an array or an object is not supported; use \$in for a list of values."],
        ]);
    }

    /**
     * @throws ValidationException
     */
    protected static function validatePortableRegex(string $pattern, string $field): void
    {
        try {
            PortableRegex::parse($pattern);
        } catch (InvalidPortableRegex $e) {
            throw ValidationException::withMessages([
                'where' => ["\$regex for {$field} ".$e->getMessage()],
            ]);
        }
    }

    protected static function regexMaxLength(): int
    {
        return max(1, (int) config('mozia.query.regex.max_length', 256));
    }
}
