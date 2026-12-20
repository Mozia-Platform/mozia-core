<?php

namespace App\Support\Database\Dialect\MySql;

use App\Support\Database\Dialect\Capabilities;
use App\Support\Database\Dialect\Contracts\EngineRequirements;
use App\Support\Database\Dialect\Contracts\InheritedReadSql;
use App\Support\Database\Dialect\Contracts\JsonSql;
use App\Support\Database\Dialect\Contracts\LockingSql;
use App\Support\Database\Dialect\Contracts\Pending;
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
use Illuminate\Database\MySqlConnection;

/**
 * MySQL 8.4 and MariaDB 10.11 / 11.4: one class, because almost everything is shared.
 * Where the two differ (regex library, timeout variable, error codes, dump client) the
 * concern asks engine().
 */
class MySqlFamilyDialect implements SqlDialect
{
    protected ?JsonSql $json = null;

    protected ?RegexSql $regex = null;

    protected ?SessionSql $session = null;

    protected ?QueryErrorClassifier $errors = null;

    protected ?RecordAclSql $recordAcl = null;

    protected ?SearchSql $search = null;

    protected ?RelationReferenceSql $relations = null;

    protected ?LockingSql $locks = null;

    /**
     * @param  Engine|null  $engine  null on the `mysql` driver: MySQL or MariaDB, decided on first use
     */
    public function __construct(
        protected Connection $connection,
        protected ?Engine $engine = null,
    ) {}

    public function engine(): Engine
    {
        return $this->engine ??= $this->connection instanceof MySqlConnection && $this->connection->isMaria()
            ? Engine::MariaDb
            : Engine::MySql;
    }

    /**
     * The same for MySQL and MariaDB, so it needs no connection. A security path counts
     * as SQL only once its concern is no longer Pending.
     */
    public function capabilities(): Capabilities
    {
        return new Capabilities(
            partitioning: false,
            fieldIndexes: false,
            transactionalDdl: false,
            statementTimeout: ! $this->session() instanceof Pending,
            sqlRecordAcl: ! $this->recordAcl() instanceof Pending,
            sqlSearch: ! $this->search() instanceof Pending,
            sqlRelationReferences: ! $this->relations() instanceof Pending,
            // D6: DB-10's connection grammar maps timestamp() to DATETIME; deployment-check
            // verifies that no TIMESTAMP column remains.
            temporalType: 'datetime',
        );
    }

    public function json(): JsonSql
    {
        return $this->json ??= new MySqlFamilyJsonSql;
    }

    public function regex(): RegexSql
    {
        return $this->regex ??= new MySqlFamilyRegexSql;
    }

    public function session(): SessionSql
    {
        // DB-5: the limit is set on this connection, under the variable this engine has.
        // The engine is asked only when a limit is applied, so capabilities() stays
        // connection-free.
        return $this->session ??= new MySqlFamilySessionSql($this->connection, $this->engine(...));
    }

    public function errors(): QueryErrorClassifier
    {
        return $this->errors ??= new MySqlFamilyQueryErrorClassifier;
    }

    public function recordAcl(): RecordAclSql
    {
        return $this->recordAcl ??= new MySqlFamilyRecordAclSql;
    }

    public function inheritedRead(): InheritedReadSql
    {
        return new MySqlFamilyInheritedReadSql;
    }

    public function search(): SearchSql
    {
        // The collation of the search clauses differs between MySQL and MariaDB; the engine
        // is asked only when SQL is built, so resolving the dialect still runs no query.
        return $this->search ??= new MySqlFamilySearchSql(fn (): Engine => $this->engine());
    }

    public function relations(): RelationReferenceSql
    {
        return $this->relations ??= new MySqlFamilyRelationReferenceSql;
    }

    public function locks(): LockingSql
    {
        return $this->locks ??= new MySqlFamilyLockingSql;
    }

    public function requirements(): EngineRequirements
    {
        return new MySqlFamilyRequirements($this->connection, $this);
    }

    public function recordShapes(): RecordShapeSql
    {
        return new MySqlFamilyRecordShapeSql;
    }
}
