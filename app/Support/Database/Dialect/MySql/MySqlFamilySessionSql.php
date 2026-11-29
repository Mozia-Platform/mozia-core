<?php

namespace App\Support\Database\Dialect\MySql;

use App\Support\Database\Dialect\Contracts\SessionSql;
use App\Support\Database\Dialect\Engine;
use Closure;
use Illuminate\Database\Connection;
use Throwable;

/**
 * D3 execution limit on the MySQL family: MySQL's `max_execution_time` (milliseconds,
 * read-only SELECTs, which the count and the page are) and MariaDB's `max_statement_time`
 * (seconds, every statement).
 *
 * The session's own value is read first and put back in `finally`, after success and after
 * an error alike, so no later statement on the connection runs under the limit. If putting
 * it back fails -- the connection was lost, say -- the connection is dropped, so the next
 * statement reconnects to a fresh session with the server's defaults rather than run under
 * a limit nobody restored; the original outcome is what the caller sees.
 */
class MySqlFamilySessionSql implements SessionSql
{
    /**
     * @param  Closure(): Engine  $engine  the dialect's engine, asked only when a limit is applied
     */
    public function __construct(
        protected Connection $connection,
        protected Closure $engine,
    ) {}

    public function withStatementTimeout(int $milliseconds, callable $callback): mixed
    {
        $variable = $this->variable();
        $previous = $this->connection->selectOne("SELECT @@SESSION.{$variable} AS v")->v;

        $this->set($variable, $this->value($variable, max(1, $milliseconds)));

        try {
            return $callback();
        } finally {
            try {
                $this->set($variable, $this->restored($variable, $previous));
            } catch (Throwable) {
                $this->connection->disconnect();
            }
        }
    }

    protected function variable(): string
    {
        return ($this->engine)() === Engine::MariaDb ? 'max_statement_time' : 'max_execution_time';
    }

    /** The limit in the variable's own unit: whole milliseconds, or seconds with three decimals. */
    protected function value(string $variable, int $milliseconds): string
    {
        return $variable === 'max_statement_time'
            ? sprintf('%.3F', $milliseconds / 1000)
            : (string) $milliseconds;
    }

    /** The value read back, kept to a number so it can be written into the SET. */
    protected function restored(string $variable, mixed $previous): string
    {
        return $variable === 'max_statement_time'
            ? sprintf('%.6F', (float) $previous)
            : (string) max(0, (int) $previous);
    }

    /**
     * Inlined, not bound: a numeric literal Core formatted itself, and SET of a system
     * variable is not something every server prepares with a placeholder.
     */
    protected function set(string $variable, string $value): void
    {
        $this->connection->statement("SET SESSION {$variable} = {$value}");
    }
}
