<?php

namespace App\Support\Database\Dialect\MySql;

use App\Support\Database\Dialect\Contracts\Pending;
use App\Support\Database\Dialect\Contracts\SessionSql;
use App\Support\Database\Dialect\DialectFeatureNotImplemented;

/**
 * Pending: MySQL `max_execution_time` and MariaDB `max_statement_time`, with the previous
 * session value restored, are DB-5 (D3). Until then a `$regex` read on the MySQL family is
 * unbounded, as before 1.2, and Capabilities::$statementTimeout is false.
 */
class MySqlFamilySessionSql implements Pending, SessionSql
{
    public function withStatementTimeout(int $milliseconds, callable $callback): mixed
    {
        throw DialectFeatureNotImplemented::for('SessionSql', 'DB-5');
    }
}
