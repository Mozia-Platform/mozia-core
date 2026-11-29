<?php

namespace App\Support\Database\Dialect\MySql;

use App\Support\Database\Dialect\ChecksBackupTool;
use App\Support\Database\Dialect\ChecksLegacyRecordShapes;
use App\Support\Database\Dialect\Contracts\EngineRequirements;
use App\Support\Database\Dialect\Engine;
use App\Support\Database\Dialect\RequirementCheck;
use App\Support\Database\RecordIntegrity;
use Closure;
use Illuminate\Database\Connection;
use Throwable;

/**
 * MySQL 8.4 and MariaDB 10.11 / 11.4 lines of deployment-check (contract 4.6).
 *
 * Every session setting is read from the session itself, so these verify what Core's
 * connection options (config/database.php, contract 4.7) actually produced, on a server at
 * vendor defaults. Schema checks read this database only (`table_schema = DATABASE()`).
 * A check that cannot be read reports its failure state: an unverified setting Core relies
 * on is not assumed to be right. Details never carry a driver message, which can name hosts
 * and users; only the exception class.
 */
class MySqlFamilyRequirements implements EngineRequirements
{
    use ChecksBackupTool;
    use ChecksLegacyRecordShapes;

    /** The binary NO PAD collation per engine (P6, contract 4.7 and 4.9). */
    public const COLLATIONS = [
        'mysql' => 'utf8mb4_0900_bin',
        'mariadb' => 'utf8mb4_nopad_bin',
    ];

    /**
     * The bytes of a string the MySQL family's text sort key and cursor operand keep (DB-4,
     * MySqlFamilyJsonSql::SORT_KEY_BYTES, contract Q7). ORDER BY compares only the first
     * `max_sort_length` bytes, so the server must keep at least this many.
     */
    public const SORT_KEY_BYTES = 1024;

    /** Supported server series, as major.minor (Core 1.2.0). */
    public const SUPPORTED_SERIES = [
        'mysql' => ['8.4'],
        'mariadb' => ['10.11', '11.4'],
    ];

    public function __construct(
        protected Connection $connection,
        protected MySqlFamilyDialect $dialect,
    ) {}

    public function checks(): array
    {
        $engine = $this->dialect->engine();

        // UnsupportedDialect extends the MySQL-family dialect; deployment-check refuses
        // that engine on its own line.
        if (! $engine->isMySqlFamily()) {
            return [];
        }

        $checks = [$this->version($engine)];

        if ($engine === Engine::MariaDb && $this->connection->getDriverName() === 'mysql') {
            $checks[] = new RequirementCheck('database_driver', RequirementCheck::WARN, 'The server is MariaDB but DB_CONNECTION is mysql. Use DB_CONNECTION=mariadb, which carries the MariaDB connection defaults.');
        }

        return [
            ...$checks,
            $this->isolation($engine),
            $this->timeZone(),
            $this->collation($engine),
            $this->strictMode(),
            $this->sortLength(),
            $this->storageEngine(),
            $this->binlog(),
            $this->temporalColumns(),
            $this->compositeKey(),
            $this->fieldIndexes(),
            $this->legacyRecordShapesCheck($this->connection, "JSON_TYPE({$this->connection->getQueryGrammar()->wrap('records.data')}) = 'ARRAY'"),
            $this->backupToolCheck($this->connection, $engine),
        ];
    }

    /**
     * The `database` row. Like PostgreSQL's, a runtime compatibility check that names the
     * exact version and never claims certification. Outside production an unsupported
     * series is a warning, so a developer's server still works.
     */
    protected function version(Engine $engine): RequirementCheck
    {
        return $this->guard('database', RequirementCheck::FAIL, function () use ($engine): RequirementCheck {
            $raw = (string) $this->connection->selectOne('select version() as v')->v;
            preg_match('/^(\d+)\.(\d+)\.(\d+)/', $raw, $m);
            $version = $m === [] ? 'version unknown' : "{$m[1]}.{$m[2]}.{$m[3]}";
            $series = self::SUPPORTED_SERIES[$engine->value];
            $label = $engine->label();

            if ($m !== [] && in_array("{$m[1]}.{$m[2]}", $series, true)) {
                return new RequirementCheck('database', RequirementCheck::OK, "Connected ({$label} {$version}), a Core 1.2.0 target series. This is a runtime compatibility check, not release certification.");
            }

            return new RequirementCheck(
                'database',
                app()->environment('production') ? RequirementCheck::FAIL : RequirementCheck::WARN,
                "Connected ({$label} {$version}). Core 1.2.0 supports {$label} ".implode(' and ', $series).'.',
            );
        });
    }

    /**
     * P5: the A2 delete guard's correctness argument needs READ COMMITTED. MariaDB 10.11
     * has only tx_isolation; MySQL 8.4 only transaction_isolation (PRB-09).
     */
    protected function isolation(Engine $engine): RequirementCheck
    {
        return $this->guard('database_isolation', RequirementCheck::FAIL, function () use ($engine): RequirementCheck {
            $level = $engine === Engine::MySql
                ? $this->variable('transaction_isolation')
                : $this->variable('transaction_isolation', 'tx_isolation');

            return $level === 'READ-COMMITTED'
                ? new RequirementCheck('database_isolation', RequirementCheck::OK, 'Sessions run at READ COMMITTED.')
                : new RequirementCheck('database_isolation', RequirementCheck::FAIL, "Sessions run at {$level}. Core requires READ COMMITTED on MySQL and MariaDB: under REPEATABLE READ a restrict-on-delete check can miss a reference committed while it waited for its lock (P5). Core sets it through the connection option isolation_level; remove the DB_ISOLATION_LEVEL override.");
        });
    }

    /** D6/P7: DATETIME values are UTC; a session in another zone would shift NOW() and defaults. */
    protected function timeZone(): RequirementCheck
    {
        return $this->guard('database_time_zone', RequirementCheck::FAIL, function (): RequirementCheck {
            $zone = $this->variable('time_zone');

            return $zone === '+00:00'
                ? new RequirementCheck('database_time_zone', RequirementCheck::OK, 'Sessions run in UTC (+00:00).')
                : new RequirementCheck('database_time_zone', RequirementCheck::FAIL, "Sessions run in time zone {$zone}. Core stores UTC in DATETIME columns and requires the session time zone +00:00 (D6). Core sets it through the connection option timezone; remove the DB_TIMEZONE override.");
        });
    }

    /**
     * P6: identity lookups and unique keys compare bytes, with trailing spaces significant,
     * as on PostgreSQL. That needs the binary NO PAD collation on the session and on every
     * table (columns take their table's collation when created).
     */
    protected function collation(Engine $engine): RequirementCheck
    {
        $expected = self::COLLATIONS[$engine->value];

        return $this->guard('database_collation', RequirementCheck::FAIL, function () use ($expected): RequirementCheck {
            $session = $this->variable('collation_connection');
            $tables = array_map(
                static fn (object $row): string => "{$row->name} ({$row->collation})",
                $this->connection->select(
                    "select table_name as name, table_collation as collation from information_schema.tables where table_schema = database() and table_type = 'BASE TABLE' and table_collation <> ? order by table_name",
                    [$expected],
                ),
            );

            if ($session === $expected && $tables === []) {
                return new RequirementCheck('database_collation', RequirementCheck::OK, "Session and tables use {$expected} (binary, NO PAD).");
            }

            $problems = [];
            if ($session !== $expected) {
                $problems[] = "the session uses {$session}";
            }
            if ($tables !== []) {
                $problems[] = count($tables).' table(s) use another collation: '.implode(', ', array_slice($tables, 0, 5)).(count($tables) > 5 ? ', ...' : '');
            }

            return new RequirementCheck('database_collation', RequirementCheck::FAIL, 'Core requires '.$expected.' (binary, NO PAD), so that logins, keys and slugs compare exactly as on PostgreSQL (P6), but '.implode('; ', $problems).'. Remove the DB_COLLATION override; tables created under another collation need a fresh install (MySQL-family support is for fresh installs only).');
        });
    }

    protected function strictMode(): RequirementCheck
    {
        return $this->guard('database_strict_mode', RequirementCheck::FAIL, function (): RequirementCheck {
            $modes = explode(',', strtoupper($this->variable('sql_mode')));

            return array_intersect(['STRICT_TRANS_TABLES', 'STRICT_ALL_TABLES'], $modes) !== []
                ? new RequirementCheck('database_strict_mode', RequirementCheck::OK, 'Strict SQL mode is on.')
                : new RequirementCheck('database_strict_mode', RequirementCheck::FAIL, 'Strict SQL mode is off: the server would truncate or coerce invalid values instead of refusing them. Core sets it through the connection option strict; remove the DB_STRICT override.');
        });
    }

    /**
     * D4/Q7: record sorts and keyset cursors cut text keys to SORT_KEY_BYTES on both sides.
     * Below that, ORDER BY would compare fewer bytes than the cursor comparison does, and a
     * cursor walk over long strings could skip or repeat records. The server default is
     * 1024, so this fails only where someone lowered it.
     */
    protected function sortLength(): RequirementCheck
    {
        return $this->guard('database_sort_length', RequirementCheck::FAIL, function (): RequirementCheck {
            $length = (int) $this->variable('max_sort_length');
            $required = self::SORT_KEY_BYTES;

            return $length >= $required
                ? new RequirementCheck('database_sort_length', RequirementCheck::OK, "max_sort_length is {$length} bytes, at least the {$required} that record sort keys use.")
                : new RequirementCheck('database_sort_length', RequirementCheck::FAIL, "max_sort_length is {$length} bytes. Record sort keys and cursors compare the first {$required} bytes of text, and a server that sorts on fewer can skip or repeat records in a paginated read. Set max_sort_length to {$required} or more (the server default is 1024).");
        });
    }

    protected function storageEngine(): RequirementCheck
    {
        return $this->guard('database_storage_engine', RequirementCheck::FAIL, function (): RequirementCheck {
            $tables = array_map(
                static fn (object $row): string => "{$row->name} ({$row->engine})",
                $this->connection->select("select table_name as name, engine as engine from information_schema.tables where table_schema = database() and table_type = 'BASE TABLE' and upper(engine) <> 'INNODB' order by table_name"),
            );

            return $tables === []
                ? new RequirementCheck('database_storage_engine', RequirementCheck::OK, 'Every table uses InnoDB.')
                : new RequirementCheck('database_storage_engine', RequirementCheck::FAIL, count($tables).' table(s) do not use InnoDB, which Core needs for transactions, row locks and foreign keys: '.implode(', ', array_slice($tables, 0, 5)).(count($tables) > 5 ? ', ...' : '').'.');
        });
    }

    /**
     * READ COMMITTED with a binary log needs row-based (or mixed) logging; under STATEMENT
     * format InnoDB refuses writes at READ COMMITTED.
     */
    protected function binlog(): RequirementCheck
    {
        return $this->guard('database_binlog', RequirementCheck::FAIL, function (): RequirementCheck {
            $row = $this->connection->selectOne('select @@log_bin as log_bin, @@binlog_format as format');

            if (! in_array(strtoupper((string) $row->log_bin), ['1', 'ON'], true)) {
                return new RequirementCheck('database_binlog', RequirementCheck::OK, 'The binary log is off.');
            }

            $format = strtoupper((string) $row->format);

            return in_array($format, ['ROW', 'MIXED'], true)
                ? new RequirementCheck('database_binlog', RequirementCheck::OK, "The binary log uses {$format} format.")
                : new RequirementCheck('database_binlog', RequirementCheck::FAIL, "The binary log uses {$format} format, which InnoDB refuses for writes at READ COMMITTED. Set binlog_format=ROW on the server.");
        });
    }

    /** D6: a TIMESTAMP column ends on 2038-01-19 and is converted through the session zone. */
    protected function temporalColumns(): RequirementCheck
    {
        return $this->guard('database_temporal_columns', RequirementCheck::FAIL, function (): RequirementCheck {
            $count = (int) $this->connection->selectOne("select count(*) as n from information_schema.columns where table_schema = database() and data_type = 'timestamp'")->n;

            return $count === 0
                ? new RequirementCheck('database_temporal_columns', RequirementCheck::OK, 'Date-time columns are DATETIME (UTC), with no 2038 limit.')
                : new RequirementCheck('database_temporal_columns', RequirementCheck::FAIL, "{$count} column(s) are TIMESTAMP, which ends on 2038-01-19 (D6). Core 1.2.0 creates DATETIME columns on MySQL and MariaDB; tables created by an earlier version need a fresh install (MySQL-family support is for fresh installs only).");
        });
    }

    /** P8: a record must name a collection of its own app, as REL-07A ensures on PostgreSQL. */
    protected function compositeKey(): RequirementCheck
    {
        $name = $this->compositeKeyName();

        return $this->guard('database_composite_key', RequirementCheck::FAIL, function () use ($name): RequirementCheck {
            $present = (int) $this->connection->selectOne(
                "select count(*) as n from information_schema.table_constraints where constraint_schema = database() and table_name = 'records' and constraint_type = 'FOREIGN KEY' and constraint_name = ?",
                [$name],
            )->n > 0;

            return $present
                ? new RequirementCheck('database_composite_key', RequirementCheck::OK, "records ({$name}) requires a collection of the record's own app.")
                : new RequirementCheck('database_composite_key', RequirementCheck::FAIL, "The composite key {$name} is missing, so a record could name another app's collection (P8). Run `php artisan migrate`; if it refuses, `php artisan mozia:records-orphans` lists the rows in the way.");
        });
    }

    protected function fieldIndexes(): RequirementCheck
    {
        return $this->dialect->capabilities()->fieldIndexes
            ? new RequirementCheck('database_field_indexes', RequirementCheck::OK, '`indexed: true` creates an index.')
            : new RequirementCheck('database_field_indexes', RequirementCheck::INFO, '`indexed: true` is not applied on MySQL/MariaDB (D5): queries on that field still work, without an index.');
    }

    protected function compositeKeyName(): string
    {
        foreach (RecordIntegrity::KEYS as $key) {
            if (count($key['columns']) > 1) {
                return $key['name'];
            }
        }

        return 'records_collection_id_app_id_foreign';
    }

    /**
     * The session value of the first variable this server has, of the names given.
     */
    protected function variable(string ...$names): string
    {
        $last = null;

        foreach ($names as $name) {
            try {
                return (string) $this->connection->selectOne("select @@SESSION.{$name} as v")->v;
            } catch (Throwable $e) {
                $last = $e;
            }
        }

        throw $last;
    }

    /**
     * @param  Closure(): RequirementCheck  $check
     */
    protected function guard(string $capability, string $failState, Closure $check): RequirementCheck
    {
        try {
            return $check();
        } catch (Throwable $e) {
            return new RequirementCheck($capability, $failState, 'Could not be verified ('.get_class($e).'), so it is not assumed to be right.');
        }
    }
}
