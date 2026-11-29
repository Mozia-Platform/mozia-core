<?php

namespace Tests\Support;

use Closure;
use Exception;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use PDOException;
use ReflectionProperty;

/**
 * Make one kind of write fail, for the tests that check nothing is left half-done.
 *
 * PostgreSQL tests use a real trigger, created inside RefreshDatabase's transaction and
 * rolled back with it. MySQL and MariaDB cannot do that: CREATE TRIGGER is DDL, which
 * commits the test's transaction implicitly. There the failure is raised at the driver
 * boundary instead, just before the matching statement would run, as the
 * QueryException a SIGNAL from a trigger produces (SQLSTATE 45000): the statement never
 * reaches the database, and the caller sees the same exception, with the same SQLSTATE
 * and driver error number, at the same point.
 */
final class ForcedWriteFailure
{
    private bool $active = true;

    /**
     * @param  Closure(string): bool  $matches  given the lowercased SQL
     */
    private function __construct(private readonly Closure $matches, private readonly string $message) {}

    /**
     * @param  Closure(string): bool  $matches
     */
    public static function on(Connection $connection, Closure $matches, string $message): self
    {
        $failure = new self($matches, $message);

        $connection->beforeExecuting(function (string $query, array $bindings, Connection $connection) use ($failure): void {
            if ($failure->active && ($failure->matches)(strtolower($query))) {
                throw new QueryException((string) $connection->getName(), $query, $bindings, self::signal($failure->message));
            }
        });

        return $failure;
    }

    /**
     * The PDOException a trigger's SIGNAL raises on MySQL and MariaDB, identity included:
     * SQLSTATE '45000' as its code and errorInfo ['45000', 1644, message] (ER_SIGNAL_EXCEPTION).
     * QueryException copies both, so code that classifies by SQLSTATE or driver error number
     * sees exactly what a real trigger produces.
     */
    public static function signal(string $message): PDOException
    {
        $exception = new PDOException("SQLSTATE[45000]: <<Unknown error>>: 1644 {$message}");
        $exception->errorInfo = ['45000', 1644, $message];

        // PDOException's code is a string SQLSTATE; its constructor only takes an int. Set
        // through reflection: the earlier bound closure left it 0 (F1 run 203).
        (new ReflectionProperty(Exception::class, 'code'))->setValue($exception, '45000');

        return $exception;
    }

    public function stop(): void
    {
        $this->active = false;
    }
}
