<?php

namespace App\Support\Database\Dialect\Postgres;

use App\Support\Database\Dialect\Contracts\LockingSql;
use App\Support\Database\Dialect\Contracts\Pending;
use App\Support\Database\Dialect\DialectFeatureNotImplemented;
use Illuminate\Database\Eloquent\Builder;

/**
 * Pending: the PostgreSQL SQL still lives in its feature class and moves here, unchanged
 * except where an approved D-decision says otherwise, in DB-8.
 */
class PostgresLockingSql implements LockingSql, Pending
{
    public function lockForUpdateCount(Builder $query): int
    {
        throw $this->pending();
    }

    protected function pending(): DialectFeatureNotImplemented
    {
        return DialectFeatureNotImplemented::for('LockingSql', 'DB-8');
    }
}
