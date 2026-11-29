<?php

namespace App\Support\Database\Dialect\MySql;

use App\Support\Database\Dialect\Contracts\Pending;
use App\Support\Database\Dialect\Contracts\RelationReferenceSql;
use App\Support\Database\Dialect\DialectFeatureNotImplemented;
use App\Support\Database\Dialect\SqlFragment;

/**
 * Pending: implemented in DB-8. Until then the MySQL family keeps its pre-1.2 code path and
 * Capabilities reports the gap.
 */
class MySqlFamilyRelationReferenceSql implements Pending, RelationReferenceSql
{
    public function referencesId(string $data, string $field, int $id): SqlFragment
    {
        throw $this->pending();
    }

    public function referencesLiveRecordIn(string $data, string $field, int $appId, int $collectionId): SqlFragment
    {
        throw $this->pending();
    }

    protected function pending(): DialectFeatureNotImplemented
    {
        return DialectFeatureNotImplemented::for('RelationReferenceSql', 'DB-8');
    }
}
