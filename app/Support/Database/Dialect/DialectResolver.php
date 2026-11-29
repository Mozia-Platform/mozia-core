<?php

namespace App\Support\Database\Dialect;

use App\Support\Database\Dialect\MySql\MySqlFamilyDialect;
use App\Support\Database\Dialect\MySql\UnsupportedDialect;
use App\Support\Database\Dialect\Postgres\PostgresDialect;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use WeakMap;

/**
 * The dialect of a connection, chosen by its driver and remembered per connection
 * object, so a purged and reconnected connection gets a fresh one. Bound as a singleton.
 *
 * Choosing never runs a query: `mariadb` is MariaDB, and on `mysql` the MySQL/MariaDB
 * distinction is made only when something asks for engine().
 */
class DialectResolver
{
    /** @var WeakMap<Connection, SqlDialect> */
    protected WeakMap $dialects;

    public function __construct()
    {
        $this->dialects = new WeakMap;
    }

    public function for(?Connection $connection = null): SqlDialect
    {
        $connection ??= DB::connection();

        return $this->dialects[$connection] ??= $this->make($connection);
    }

    protected function make(Connection $connection): SqlDialect
    {
        return match ($connection->getDriverName()) {
            'pgsql' => new PostgresDialect($connection),
            'mariadb' => new MySqlFamilyDialect($connection, Engine::MariaDb),
            'mysql' => new MySqlFamilyDialect($connection),
            default => new UnsupportedDialect($connection),
        };
    }
}
