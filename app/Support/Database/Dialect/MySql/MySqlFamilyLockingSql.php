<?php

namespace App\Support\Database\Dialect\MySql;

use App\Support\Database\Dialect\Contracts\LockingSql;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;

/**
 * Locks on MySQL 8.4 and MariaDB 10.11 / 11.4 (DB-8).
 *
 * lockForUpdateCount() does not put the locking clause in a derived table, as PostgreSQL
 * does: MariaDB's support for it is unproven (P9, PRB-07). It locks in keyset chunks
 * instead -- `SELECT id ... WHERE id > ? ORDER BY id LIMIT n FOR UPDATE`, the statement
 * CollectionService already uses -- so the rows are locked in ascending id, and PHP never
 * holds more than one chunk of ids. Each chunk's locks are held until the transaction ends.
 */
class MySqlFamilyLockingSql implements LockingSql
{
    public const LOCK_CHUNK = 1000;

    public function lockForUpdateCount(Builder $query): int
    {
        $count = 0;
        $after = 0;

        do {
            $ids = (clone $query)
                ->where('id', '>', $after)
                ->orderBy('id')
                ->limit(self::LOCK_CHUNK)
                ->lockForUpdate()
                ->pluck('id');

            $count += $ids->count();
            $after = (int) ($ids->last() ?? $after);
        } while ($ids->count() === self::LOCK_CHUNK);

        return $count;
    }

    public function tryApplicationLock(Connection $connection, int $key, string $name): bool
    {
        return (int) $connection->selectOne('SELECT GET_LOCK(?, 0) AS locked', [$name])->locked === 1;
    }

    public function releaseApplicationLock(Connection $connection, int $key, string $name): void
    {
        $connection->selectOne('SELECT RELEASE_LOCK(?)', [$name]);
    }
}
