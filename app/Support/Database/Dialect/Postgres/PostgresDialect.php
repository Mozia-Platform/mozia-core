<?php

namespace App\Support\Database\Dialect\Postgres;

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
use Illuminate\Database\Connection;

/**
 * PostgreSQL 16, the reference engine: every behaviour here is what Core did before the
 * dialect existed, unless an approved D-decision changes it (and says so where it does).
 */
class PostgresDialect implements SqlDialect
{
    protected ?JsonSql $json = null;

    protected ?RegexSql $regex = null;

    protected ?SessionSql $session = null;

    protected ?QueryErrorClassifier $errors = null;

    public function __construct(protected Connection $connection) {}

    public function engine(): Engine
    {
        return Engine::Postgres;
    }

    /**
     * Every security path is SQL here, behind recordAcl(), search() and relations()
     * (DB-6, DB-7, DB-8).
     */
    public function capabilities(): Capabilities
    {
        return new Capabilities(
            partitioning: true,
            fieldIndexes: true,
            transactionalDdl: true,
            statementTimeout: true,
            sqlRecordAcl: true,
            sqlSearch: true,
            sqlRelationReferences: true,
            temporalType: 'timestamp',
        );
    }

    public function json(): JsonSql
    {
        return $this->json ??= new PostgresJsonSql;
    }

    public function regex(): RegexSql
    {
        return $this->regex ??= new PostgresRegexSql;
    }

    public function session(): SessionSql
    {
        return $this->session ??= new PostgresSessionSql($this->connection);
    }

    public function errors(): QueryErrorClassifier
    {
        return $this->errors ??= new PostgresQueryErrorClassifier;
    }

    public function recordAcl(): RecordAclSql
    {
        return new PostgresRecordAclSql;
    }

    public function inheritedRead(): InheritedReadSql
    {
        return new PostgresInheritedReadSql;
    }

    public function search(): SearchSql
    {
        return new PostgresSearchSql;
    }

    public function relations(): RelationReferenceSql
    {
        return new PostgresRelationReferenceSql;
    }

    public function locks(): LockingSql
    {
        return new PostgresLockingSql;
    }

    public function requirements(): EngineRequirements
    {
        return new PostgresRequirements($this->connection, $this);
    }

    public function recordShapes(): RecordShapeSql
    {
        return new PostgresRecordShapeSql;
    }
}
