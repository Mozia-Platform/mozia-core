<?php

namespace App\Support\Database\Dialect\MySql;

use App\Support\Database\Dialect\Capabilities;
use App\Support\Database\Dialect\Contracts\JsonSql;
use App\Support\Database\Dialect\Engine;

/**
 * Any driver Core does not support -- SQLite in unit tests. It claims no capability, and it
 * runs no record query: since 1.2.0 the MySQL-family SQL it would inherit is MySQL's
 * (binary casts, LEFT, DECIMAL(65,30)), which SQLite would read with other meanings, so
 * json() refuses every expression (UnsupportedJsonSql, R2-F3). Resolving it, its engine and
 * its capabilities still work without a query. deployment-check refuses it in production
 * (DB-3); the security paths refuse it too (DB-6..DB-8).
 */
class UnsupportedDialect extends MySqlFamilyDialect
{
    public function engine(): Engine
    {
        return Engine::Unsupported;
    }

    public function json(): JsonSql
    {
        return $this->json ??= new UnsupportedJsonSql;
    }

    public function capabilities(): Capabilities
    {
        return new Capabilities(
            partitioning: false,
            fieldIndexes: false,
            transactionalDdl: false,
            statementTimeout: false,
            sqlRecordAcl: false,
            sqlSearch: false,
            sqlRelationReferences: false,
            temporalType: 'timestamp',
        );
    }
}
