<?php

namespace App\Support\Database\Dialect\MySql;

use App\Support\Database\Dialect\Contracts\Pending;
use App\Support\Database\Dialect\Contracts\RecordAclSql;
use App\Support\Database\Dialect\DialectFeatureNotImplemented;
use App\Support\Database\Dialect\SqlFragment;

/**
 * Pending: implemented in DB-6. Until then the MySQL family keeps its pre-1.2 code path and
 * Capabilities reports the gap.
 */
class MySqlFamilyRecordAclSql implements Pending, RecordAclSql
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
