<?php

namespace App\Support\Database\Dialect;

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

/**
 * The engine-specific SQL Core needs, for one connection.
 *
 * Feature code asks the dialect instead of comparing driver names. Resolve it with
 * DialectResolver::for(). The contract, per engine and per method, is
 * launch/stage2/SQL_DIALECT_CONTRACT.md.
 */
interface SqlDialect
{
    /**
     * The engine. On the `mysql` driver this tells MySQL from MariaDB by the server's
     * version string, so it may open the connection.
     */
    public function engine(): Engine;

    /** Never opens the connection. */
    public function capabilities(): Capabilities;

    public function json(): JsonSql;

    public function regex(): RegexSql;

    public function session(): SessionSql;

    public function errors(): QueryErrorClassifier;

    public function recordAcl(): RecordAclSql;

    /**
     * ADR 0001 §F7 — the inheriting-child read predicate. Available wherever recordAcl() is
     * (capabilities()->sqlRecordAcl); it composes the same clauses.
     */
    public function inheritedRead(): InheritedReadSql;

    public function search(): SearchSql;

    public function relations(): RelationReferenceSql;

    public function locks(): LockingSql;

    public function requirements(): EngineRequirements;

    public function recordShapes(): RecordShapeSql;
}
