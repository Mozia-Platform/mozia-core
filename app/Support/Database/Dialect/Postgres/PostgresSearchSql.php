<?php

namespace App\Support\Database\Dialect\Postgres;

use App\Support\Database\Dialect\Contracts\Pending;
use App\Support\Database\Dialect\Contracts\SearchSql;
use App\Support\Database\Dialect\DialectFeatureNotImplemented;
use App\Support\Database\Dialect\HiddenFieldSubject;
use App\Support\Database\Dialect\SqlFragment;

/**
 * Pending: the PostgreSQL SQL still lives in its feature class and moves here, unchanged
 * except where an approved D-decision says otherwise, in DB-7.
 */
class PostgresSearchSql implements Pending, SearchSql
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
