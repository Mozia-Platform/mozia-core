<?php

namespace App\Support\Backup\Tools;

use App\Support\Database\Dialect\Engine;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * The dump tool for an engine. Resolved from the container, so tests can replace it.
 */
class DumpTools
{
    public function for(Engine $engine, ?Connection $connection = null): DatabaseDumpTool
    {
        $connection ??= DB::connection();

        return match ($engine) {
            Engine::Postgres => new PgDumpTool($connection),
            Engine::MySql => new MySqlDumpTool($connection),
            Engine::MariaDb => new MariaDbDumpTool($connection),
            Engine::Unsupported => throw new BackupToolUnavailable('mozia:backup and mozia:restore support PostgreSQL, MySQL and MariaDB.'),
        };
    }
}
