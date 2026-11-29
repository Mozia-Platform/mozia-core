<?php

namespace App\Support\Database\Dialect\MySql;

use App\Support\Database\Dialect\Capabilities;
use App\Support\Database\Dialect\Engine;

/**
 * Any driver Core does not support -- SQLite in unit tests. It keeps the SQL every
 * non-PostgreSQL driver got before 1.2 (SQLite reads json_extract() the same way), so
 * nothing that ran there breaks, and claims no capability. deployment-check refuses it in
 * production (DB-3); the security paths refuse it once their SQL lands (DB-6..DB-8).
 */
class UnsupportedDialect extends MySqlFamilyDialect
{
    public function engine(): Engine
    {
        return Engine::Unsupported;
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
