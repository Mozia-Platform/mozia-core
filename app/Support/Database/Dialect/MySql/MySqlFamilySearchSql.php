<?php

namespace App\Support\Database\Dialect\MySql;

use App\Support\Database\Dialect\Contracts\Pending;
use App\Support\Database\Dialect\Contracts\SearchSql;
use App\Support\Database\Dialect\DialectFeatureNotImplemented;
use App\Support\Database\Dialect\HiddenFieldSubject;
use App\Support\Database\Dialect\SqlFragment;

/**
 * Pending: implemented in DB-7. Until then the MySQL family keeps its pre-1.2 code path and
 * Capabilities reports the gap.
 */
class MySqlFamilySearchSql implements Pending, SearchSql
{
    public function carriesHiddenFields(string $acl): SqlFragment
    {
        throw $this->pending();
    }

    public function hiddenEntries(string $acl, HiddenFieldSubject $subject): SqlFragment
    {
        throw $this->pending();
    }

    public function visibleTermMatch(string $data, string $acl, string $term, ?SqlFragment $hiddenEntries): SqlFragment
    {
        throw $this->pending();
    }

    protected function pending(): DialectFeatureNotImplemented
    {
        return DialectFeatureNotImplemented::for('SearchSql', 'DB-7');
    }
}
