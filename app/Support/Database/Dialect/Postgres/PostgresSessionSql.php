<?php

namespace App\Support\Database\Dialect\Postgres;

use App\Support\Database\Dialect\Contracts\SessionSql;
use Illuminate\Database\Connection;

class PostgresSessionSql implements SessionSql
{
    public function __construct(protected Connection $connection) {}

    /**
     * statement_timeout, set with set_config(..., true) inside its own transaction (a
     * savepoint when one is already open), so it covers every statement $callback issues
     * and none after it. On an error the rollback discards the local setting; on success
     * it is put back explicitly, because inside an outer transaction RELEASE SAVEPOINT
     * would keep it until that transaction ends.
     */
    public function withStatementTimeout(int $milliseconds, callable $callback): mixed
    {
        $connection = $this->connection;
        $timeout = $milliseconds.'ms';

        return $connection->transaction(function () use ($connection, $callback, $timeout): mixed {
            $previous = $connection->selectOne("select current_setting('statement_timeout') as v")->v;
            $connection->select("select set_config('statement_timeout', ?, true)", [$timeout]);
            $result = $callback();
            $connection->select("select set_config('statement_timeout', ?, true)", [$previous]);

            return $result;
        });
    }
}
