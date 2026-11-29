<?php

namespace App\Support\Database\Dialect\Contracts;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;

/**
 * Locks Laravel's builder cannot express portably.
 */
interface LockingSql
{
    /**
     * Lock FOR UPDATE every row $query matches, in ascending id, and return how many there
     * are. The ids are never all loaded into PHP: PostgreSQL counts them in one statement;
     * the MySQL family locks them a bounded chunk at a time.
     */
    public function lockForUpdateCount(Builder $query): int;

    /**
     * Try, without waiting, to take a session-level application lock: one that holds
     * until releaseApplicationLock() or the end of the session, whatever transactions run
     * meanwhile. True when this session now holds it.
     *
     * PostgreSQL names the lock by $key (the advisory-lock space is bigint); the MySQL
     * family by $name (GET_LOCK names, at most 64 characters). Give both, and keep them
     * fixed: a lock is only exclusive between callers that name it alike.
     */
    public function tryApplicationLock(Connection $connection, int $key, string $name): bool;

    public function releaseApplicationLock(Connection $connection, int $key, string $name): void;
}
