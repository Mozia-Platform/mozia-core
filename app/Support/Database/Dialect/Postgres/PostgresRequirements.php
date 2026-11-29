<?php

namespace App\Support\Database\Dialect\Postgres;

use App\Support\Database\Dialect\Contracts\EngineRequirements;
use App\Support\Database\Dialect\Contracts\Pending;
use App\Support\Database\Dialect\DialectFeatureNotImplemented;

/**
 * Pending: the PostgreSQL SQL still lives in its feature class and moves here, unchanged
 * except where an approved D-decision says otherwise, in DB-3.
 */
class PostgresRequirements implements EngineRequirements, Pending
{
    public function checks(): array
    {
        throw $this->pending();
    }

    protected function pending(): DialectFeatureNotImplemented
    {
        return DialectFeatureNotImplemented::for('EngineRequirements', 'DB-3');
    }
}
