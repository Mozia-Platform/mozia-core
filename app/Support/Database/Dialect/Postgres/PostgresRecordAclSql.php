<?php

namespace App\Support\Database\Dialect\Postgres;

use App\Support\Database\Dialect\Contracts\Pending;
use App\Support\Database\Dialect\Contracts\RecordAclSql;
use App\Support\Database\Dialect\DialectFeatureNotImplemented;
use App\Support\Database\Dialect\SqlFragment;

/**
 * Pending: the PostgreSQL SQL still lives in its feature class and moves here, unchanged
 * except where an approved D-decision says otherwise, in DB-6.
 */
class PostgresRecordAclSql implements Pending, RecordAclSql
{
    public function unrestrictedRead(string $acl): SqlFragment
    {
        throw $this->pending();
    }

    public function publicRead(string $acl): SqlFragment
    {
        throw $this->pending();
    }

    public function principalIdGrant(string $acl, string $key, int $id): SqlFragment
    {
        throw $this->pending();
    }

    public function roleGrant(string $acl, string $slug): SqlFragment
    {
        throw $this->pending();
    }

    protected function pending(): DialectFeatureNotImplemented
    {
        return DialectFeatureNotImplemented::for('RecordAclSql', 'DB-6');
    }
}
