<?php

namespace App\Support\Database\Dialect\Contracts;

use App\Support\Query\Regex\PortableRegex;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;

/**
 * `$regex` matching (D3): a pattern in the portable subset, with the same meaning on
 * every engine.
 */
interface RegexSql
{
    /**
     * A predicate: the string expression $expr matches the pattern bound to its one
     * placeholder. The value bound is render()'s output, never the caller's text.
     */
    public function matches(string $expr): string;

    /** The pattern as this engine's regex library must read it to mean what D3 says. */
    public function render(PortableRegex $regex): string;

    /**
     * Called right after each statement that applied a pattern: an engine that only warns
     * when its regex library gives up must raise that here, as the QueryException its
     * QueryErrorClassifier reads, so the read answers 422 instead of dropping the rows.
     *
     * @throws QueryException
     */
    public function raiseSuppressedFailure(Connection $connection): void;
}
