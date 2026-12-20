<?php

namespace Tests\Support;

use App\Support\Database\Dialect\Capabilities;
use App\Support\Database\Dialect\Contracts\EngineRequirements;
use App\Support\Database\Dialect\Contracts\InheritedReadSql;
use App\Support\Database\Dialect\Contracts\JsonSql;
use App\Support\Database\Dialect\Contracts\LockingSql;
use App\Support\Database\Dialect\Contracts\QueryErrorClassifier;
use App\Support\Database\Dialect\Contracts\RecordAclSql;
use App\Support\Database\Dialect\Contracts\RecordShapeSql;
use App\Support\Database\Dialect\Contracts\RegexSql;
use App\Support\Database\Dialect\Contracts\RelationReferenceSql;
use App\Support\Database\Dialect\Contracts\SearchSql;
use App\Support\Database\Dialect\Contracts\SessionSql;
use App\Support\Database\Dialect\Engine;
use App\Support\Database\Dialect\SqlDialect;

/**
 * The real dialect of the engine under test, with one concern swapped by a subclass: a test
 * can make that concern fail the way the engine does without touching the others.
 */
class DelegatingSqlDialect implements SqlDialect
{
    public function __construct(protected SqlDialect $real) {}

    public function engine(): Engine
    {
        return $this->real->engine();
    }

    public function capabilities(): Capabilities
    {
        return $this->real->capabilities();
    }

    public function json(): JsonSql
    {
        return $this->real->json();
    }

    public function regex(): RegexSql
    {
        return $this->real->regex();
    }

    public function session(): SessionSql
    {
        return $this->real->session();
    }

    public function errors(): QueryErrorClassifier
    {
        return $this->real->errors();
    }

    public function recordAcl(): RecordAclSql
    {
        return $this->real->recordAcl();
    }

    public function inheritedRead(): InheritedReadSql
    {
        return $this->real->inheritedRead();
    }

    public function search(): SearchSql
    {
        return $this->real->search();
    }

    public function relations(): RelationReferenceSql
    {
        return $this->real->relations();
    }

    public function locks(): LockingSql
    {
        return $this->real->locks();
    }

    public function requirements(): EngineRequirements
    {
        return $this->real->requirements();
    }

    public function recordShapes(): RecordShapeSql
    {
        return $this->real->recordShapes();
    }
}
