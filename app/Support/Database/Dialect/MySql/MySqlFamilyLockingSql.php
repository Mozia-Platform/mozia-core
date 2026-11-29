<?php

namespace App\Support\Database\Dialect\MySql;

use App\Support\Database\Dialect\Contracts\LockingSql;
use App\Support\Database\Dialect\Contracts\Pending;
use App\Support\Database\Dialect\DialectFeatureNotImplemented;
use Illuminate\Database\Eloquent\Builder;

/**
 * Pending: implemented in DB-8. Until then the MySQL family keeps its pre-1.2 code path and
 * Capabilities reports the gap.
 */
class MySqlFamilyLockingSql implements LockingSql, Pending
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
