<?php

namespace App\Support\Database\Dialect\Postgres;

use App\Support\Database\Dialect\Contracts\LockingSql;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;

/**
 * Locks on PostgreSQL, moved from their feature classes unchanged (DB-8): the collection
 * delete's count (LegacyRelationDeleteRules) and the administrator bootstrap's advisory
 * lock (BootstrapAdmin).
 */
class PostgresLockingSql implements LockingSql
{
    /**
     * One statement: `SELECT count(*) FROM (SELECT id ... ORDER BY id FOR UPDATE) AS locked`.
     */
    public function lockForUpdateCount(Builder $query): int
    {
        $lock = (clone $query)
            ->orderBy('id')
            ->lockForUpdate()
            ->select('id');

        return $lock->getConnection()->query()->fromSub($lock, 'locked')->count();
    }

    public function tryApplicationLock(Connection $connection, int $key, string $name): bool
    {
        return (bool) $connection->selectOne('SELECT pg_try_advisory_lock(?) AS locked', [$key])->locked;
    }

    public function releaseApplicationLock(Connection $connection, int $key, string $name): void
    {
        $connection->selectOne('SELECT pg_advisory_unlock(?)', [$key]);
    }
}
