<?php

namespace App\Support\Database\Dialect\Contracts;

/**
 * Session-scoped execution limits (D3).
 */
interface SessionSql
{
    /**
     * Run $callback with every statement it issues limited to $milliseconds, and put the
     * session's previous limit back before returning or throwing, so no later statement
     * on the connection runs under it.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function withStatementTimeout(int $milliseconds, callable $callback): mixed;
}
