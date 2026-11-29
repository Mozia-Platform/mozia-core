<?php

namespace App\Support\Database\Dialect\MySql;

use App\Support\Database\Dialect\Contracts\EngineRequirements;
use App\Support\Database\Dialect\Contracts\Pending;
use App\Support\Database\Dialect\DialectFeatureNotImplemented;

/**
 * Pending: implemented in DB-3. Until then the MySQL family keeps its pre-1.2 code path and
 * Capabilities reports the gap.
 */
class MySqlFamilyRequirements implements EngineRequirements, Pending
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
