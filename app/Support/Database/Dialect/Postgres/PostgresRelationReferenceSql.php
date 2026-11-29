<?php

namespace App\Support\Database\Dialect\Postgres;

use App\Support\Database\Dialect\Contracts\Pending;
use App\Support\Database\Dialect\Contracts\RelationReferenceSql;
use App\Support\Database\Dialect\DialectFeatureNotImplemented;
use App\Support\Database\Dialect\SqlFragment;

/**
 * Pending: the PostgreSQL SQL still lives in its feature class and moves here, unchanged
 * except where an approved D-decision says otherwise, in DB-8.
 */
class PostgresRelationReferenceSql implements Pending, RelationReferenceSql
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
