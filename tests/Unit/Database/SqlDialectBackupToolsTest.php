<?php

use App\Support\Backup\MaintenanceWindow;
use App\Support\Backup\Tools\BackupToolUnavailable;
use App\Support\Backup\Tools\DumpTools;
use App\Support\Backup\Tools\MariaDbDumpTool;
use App\Support\Backup\Tools\MySqlDumpInspection;
use App\Support\Backup\Tools\MySqlDumpTool;
use App\Support\Backup\Tools\PgDumpTool;
use App\Support\Database\Dialect\Engine;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

uses(TestCase::class);

/*
 * Stage 2 DB-12: the dump tools per engine. Nothing here runs a database client: commands
 * are compared as argument lists, dumps are files written by the test, and client binaries
 * are stub scripts. The end-to-end backup and restore per engine is G8.
 */

/**
 * A connection object (never opened) with the given driver and settings.
 *
 * @param  array<string, mixed>  $settings
 */
function btConnection(string $driver, array $settings = []): Connection
{
    $name = 'bt_'.$driver;
    DB::purge($name);
    config(["database.connections.{$name}" => array_merge([
        'driver' => $driver,
        'host' => 'db.internal',
        'port' => $driver === 'pgsql' ? '5432' : '3306',
        'database' => 'mozia_prod',
        'username' => 'mozia',
        'password' => 's3cret',
        'unix_socket' => '',
        'options' => [],
    ], $settings)]);

    return DB::connection($name);
}

/** A PgDumpTool that records each command instead of running it. */
function btPg(string $output = ''): PgDumpTool
{
    return new class(btConnection('pgsql'), $output) extends PgDumpTool
    {
        /** @var list<list<string>> */
        public array $commands = [];

        public function __construct(Connection $connection, private string $output)
        {
            parent::__construct($connection);
        }

        protected function run(array $command, string $tool): string
        {
            $this->commands[] = $command;

            return $this->output;
        }
    };
}

function btDir(): string
{
    $dir = sys_get_temp_dir().'/mozia-bt-'.bin2hex(random_bytes(4));
    mkdir($dir, 0700, true);

    return $dir;
}

/** Stub client binaries that print $version for --version. */
function btBinaries(array $tools, string $version): string
{
    return btBinaryVersions(array_fill_keys($tools, $version));
}

/**
 * Stub client binaries, each printing its own --version line, and for --help a list of the
 * restore-safety options (all of them unless $help says otherwise).
 *
 * @param  array<string, string>  $versions  tool => version line
 */
function btBinaryVersions(array $versions, string $help = '  --binary-mode  --system-command  --sandbox'): string
{
    $dir = btDir();

    foreach ($versions as $tool => $version) {
        file_put_contents("{$dir}/{$tool}", "#!/bin/sh\nif [ \"\$1\" = --help ]; then echo '{$help}'; else echo '{$version}'; fi\n");
        chmod("{$dir}/{$tool}", 0755);
    }

    return $dir;
}

afterEach(function (): void {
    foreach (File::glob(sys_get_temp_dir().'/mozia-bt-*') as $dir) {
        File::deleteDirectory($dir);
    }
});

// --- PostgreSQL: exactly the Core 1.1 commands -------------------------------------------

test('the PostgreSQL commands and environment are unchanged', function (): void {
    config(['mozia.backup.pg_bin_dir' => '']);
    $tool = btPg("1; 2\n3; 4\n");

    $entries = $tool->verifyArchive('/b/database.dump');
    $tool->restore('/b/database.dump');

    expect($entries)->toBe(2)
        ->and($tool->commands)->toBe([
            ['pg_restore', '--list', '/b/database.dump'],
            ['pg_restore', '--exit-on-error', '--single-transaction', '--no-owner', '--no-privileges', '--dbname=mozia_prod', '/b/database.dump'],
        ])
        ->and($tool->environment())->toBe([
            'PGHOST' => 'db.internal',
            'PGPORT' => '5432',
            'PGUSER' => 'mozia',
            'PGPASSWORD' => 's3cret',
            'PGDATABASE' => 'mozia_prod',
            'PGSSLMODE' => 'prefer',
        ])
        ->and($tool->supportsOnline())->toBeTrue()
        ->and($tool->restoresAtomically())->toBeTrue();

    config(['mozia.backup.pg_bin_dir' => '/opt/pg16/bin/']);
    expect($tool->binary('pg_dump'))->toBe('/opt/pg16/bin/pg_dump');
});

test('the PostgreSQL manifest section keeps its keys', function (): void {
    config(['mozia.backup.pg_bin_dir' => '']);
    $tool = btPg("pg_dump (PostgreSQL) 16.4\n");

    expect($tool->manifest('16.4'))->toBe(['driver' => 'pgsql', 'server_version' => '16.4', 'pg_dump_version' => 'pg_dump (PostgreSQL) 16.4'])
        ->and($tool->commands)->toBe([['pg_dump', '--version']]);
});

// --- MySQL family: commands and credentials -----------------------------------------------

test('the MySQL-family dump and restore commands', function (): void {
    $mysql = new MySqlDumpTool(btConnection('mysql'));
    $mariadb = new MariaDbDumpTool(btConnection('mariadb'));
    // Never --databases (no USE, no CREATE DATABASE) and no DROP TABLE (QA2-DB12-1, -5).
    $common = ['--single-transaction', '--routines', '--triggers', '--hex-blob', '--default-character-set=utf8mb4', '--no-tablespaces', '--skip-add-drop-table'];

    expect($mysql->dumpCommand('/opt/mysql/bin/mysqldump', '/tmp/opts', '/b/database.dump'))
        ->toBe(['/opt/mysql/bin/mysqldump', '--defaults-extra-file=/tmp/opts', ...$common, '--set-gtid-purged=OFF', '--result-file=/b/database.dump', 'mozia_prod'])
        ->and($mariadb->dumpCommand('/usr/bin/mariadb-dump', '/tmp/opts', '/b/database.dump'))
        ->toBe(['/usr/bin/mariadb-dump', '--defaults-extra-file=/tmp/opts', ...$common, '--result-file=/b/database.dump', 'mozia_prod'])
        ->and($mariadb->restoreCommand('/usr/bin/mariadb', '/tmp/opts'))
        ->toBe(['/usr/bin/mariadb', '--defaults-extra-file=/tmp/opts', '--binary-mode', '--sandbox', '--default-character-set=utf8mb4', "--init-command=SET NAMES utf8mb4, SESSION sql_mode='ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'", 'mozia_prod'])
        ->and($mysql->restoreCommand('/opt/mysql/bin/mysql', '/tmp/opts'))
        ->toBe(['/opt/mysql/bin/mysql', '--defaults-extra-file=/tmp/opts', '--binary-mode', '--system-command=OFF', '--default-character-set=utf8mb4', '--init-command='.MySqlDumpTool::RESTORE_INIT_COMMAND, 'mozia_prod'])
        ->and($mysql->supportsOnline())->toBeFalse()
        ->and($mysql->restoresAtomically())->toBeFalse();
});

test('credentials go in the option file, quoted, never on the command line', function (): void {
    $tool = new MariaDbDumpTool(btConnection('mariadb', ['password' => 'p#ss w\\rd']));

    expect($tool->optionFile())->toBe("[client]\nhost=\"db.internal\"\nport=\"3306\"\nuser=\"mozia\"\npassword=\"p#ss w\\\\rd\"\nskip-ssl\n")
        ->and(implode(' ', $tool->dumpCommand('mariadb-dump', '/tmp/opts', '/b/d')))->not->toContain('p#ss');

    $quoted = new MariaDbDumpTool(btConnection('mariadb', ['password' => 'say "hi"', 'unix_socket' => '/run/mysqld.sock']));
    expect($quoted->optionFile())->toContain("password='say \"hi\"'")->toContain('socket="/run/mysqld.sock"');

    // TLS as the application's own connection has it: a CA means verify, none means none.
    $ca = PHP_VERSION_ID >= 80500 ? \Pdo\Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA;
    $verified = new MariaDbDumpTool(btConnection('mariadb', ['options' => [$ca => '/etc/ssl/db-ca.pem']]));
    expect($verified->optionFile())->toContain('ssl-ca="/etc/ssl/db-ca.pem"')->not->toContain('skip-ssl')
        ->and((new MySqlDumpTool(btConnection('mysql')))->optionFile())->not->toContain('ssl');

    $both = new MariaDbDumpTool(btConnection('mariadb', ['password' => 'it\'s "both"']));
    expect(fn () => $both->optionFile())->toThrow(BackupToolUnavailable::class, 'both');
});

// --- MySQL family: which client and which dump --------------------------------------------

test('each tool recognises only its own client', function (): void {
    $mysql = new MySqlDumpTool(btConnection('mysql'));
    $mariadb = new MariaDbDumpTool(btConnection('mariadb'));
    $oracle = 'mysqldump  Ver 8.4.3 for Linux on x86_64 (MySQL Community Server - GPL)';
    $maria114 = 'mariadb-dump from 11.4.4-MariaDB, client 10.19 for Linux (x86_64)';
    $maria1011 = 'mysqldump  Ver 10.19 Distrib 10.11.9-MariaDB, for debian-linux-gnu (x86_64)';

    expect($mysql->clientVersion($oracle))->toBe('8.4.3')
        ->and($mysql->clientVersion($maria114))->toBeNull()
        ->and($mysql->clientVersion($maria1011))->toBeNull()
        ->and($mariadb->clientVersion($maria114))->toBe('11.4.4')
        ->and($mariadb->clientVersion($maria1011))->toBe('10.11.9')
        ->and($mariadb->clientVersion($oracle))->toBeNull();
});

test('a dump is readable only when it is whole and of the right engine', function (): void {
    $dir = btDir();
    $body = "\n/*!40101 SET NAMES utf8mb4 */;\nCREATE TABLE `apps` (\n  `id` bigint\n);\n--\n-- Dumping data for table `apps`\n--\n\nCREATE TABLE `records` (\n  `id` bigint\n);\n--\n-- Dumping data for table `records`\n--\n\n-- Dump completed on 2026-11-29  0:00:00\n";
    file_put_contents("{$dir}/mysql.sql", "-- MySQL dump 10.13  Distrib 8.4.3, for Linux (x86_64)\n".$body);
    file_put_contents("{$dir}/maria114.sql", "/*M!999999\\- enable the sandbox mode */ \n-- MariaDB dump 10.19-11.4.4-MariaDB, for Linux (x86_64)\n".$body);
    file_put_contents("{$dir}/maria1011.sql", "-- MySQL dump 10.19  Distrib 10.11.9-MariaDB, for debian-linux-gnu (x86_64)\n".$body);
    file_put_contents("{$dir}/truncated.sql", "-- MariaDB dump 10.19-11.4.4-MariaDB, for Linux (x86_64)\nCREATE TABLE `apps` (\n");

    $mysql = new MySqlDumpTool(btConnection('mysql'));
    $mariadb = new MariaDbDumpTool(btConnection('mariadb'));

    expect($mysql->verifyArchive("{$dir}/mysql.sql"))->toBe(2)
        ->and($mariadb->verifyArchive("{$dir}/maria114.sql"))->toBe(2)
        ->and($mariadb->verifyArchive("{$dir}/maria1011.sql"))->toBe(2)
        ->and(fn () => $mariadb->verifyArchive("{$dir}/mysql.sql"))->toThrow(RuntimeException::class, 'not a MariaDB dump')
        ->and(fn () => $mysql->verifyArchive("{$dir}/maria1011.sql"))->toThrow(RuntimeException::class, 'not a MySQL dump')
        ->and(fn () => $mariadb->verifyArchive("{$dir}/truncated.sql"))->toThrow(RuntimeException::class, 'truncated');
});

test('a MariaDB binary named mysqldump, a missing client or an older client is refused with what to do', function (): void {
    $server = fn (string $version) => new class(btConnection('mysql'), $version) extends MySqlDumpTool
    {
        public function __construct(Connection $connection, private string $version)
        {
            parent::__construct($connection);
        }

        public function serverVersion(): string
        {
            return $this->version;
        }
    };

    config(['mozia.backup.mysql_bin_dir' => btBinaries(['mysqldump', 'mysql'], 'mysqldump from 11.4.4-MariaDB, client 10.19 for Linux')]);
    expect(fn () => $server('8.4.3')->ensureUsable())->toThrow(BackupToolUnavailable::class, 'is not a MySQL client');

    config(['mozia.backup.mysql_bin_dir' => btBinaries(['mysqldump'], 'mysqldump  Ver 8.4.3 for Linux (MySQL Community Server - GPL)')]);
    expect(fn () => $server('8.4.3')->ensureUsable())->toThrow(BackupToolUnavailable::class, 'No mysqldump and mysql in MOZIA_MYSQL_BIN_DIR=');

    config(['mozia.backup.mysql_bin_dir' => btBinaries(['mysqldump', 'mysql'], 'mysqldump  Ver 8.0.36 for Linux (MySQL Community Server - GPL)')]);
    expect(fn () => $server('8.4.3')->ensureUsable())->toThrow(BackupToolUnavailable::class, 'older than the MySQL 8.4 server');

    // The restore client is checked too: a MariaDB `mysql` beside an Oracle `mysqldump`.
    config(['mozia.backup.mysql_bin_dir' => btBinaryVersions([
        'mysqldump' => 'mysqldump  Ver 8.4.3 for Linux (MySQL Community Server - GPL)',
        'mysql' => 'mysql from 11.4.4-MariaDB, client 15.2 for Linux',
    ])]);
    expect(fn () => $server('8.4.3')->ensureUsable())->toThrow(BackupToolUnavailable::class, 'mysql is not a MySQL client');

    config(['mozia.backup.mysql_bin_dir' => btBinaryVersions([
        'mysqldump' => 'mysqldump  Ver 8.4.3 for Linux (MySQL Community Server - GPL)',
        'mysql' => 'mysql  Ver 8.4.3 for Linux on x86_64 (MySQL Community Server - GPL)',
    ])]);
    expect($server('8.4.3')->describe())->toBe('mysqldump 8.4.3');
});

test('a MariaDB backup does not restore into an older server series', function (): void {
    config(['mozia.backup.mariadb_bin_dir' => btBinaries(['mariadb-dump', 'mariadb'], 'mariadb-dump from 11.4.4-MariaDB, client 10.19 for Linux')]);
    $target = new class(btConnection('mariadb')) extends MariaDbDumpTool
    {
        public function serverVersion(): string
        {
            return '10.11.9-MariaDB-ubu2204';
        }
    };

    expect(fn () => $target->ensureRestorable(['database' => ['server_version' => '11.4.4-MariaDB']]))
        ->toThrow(BackupToolUnavailable::class, 'an older series');

    $target->ensureRestorable(['database' => ['server_version' => '10.11.6-MariaDB']]);
    expect(true)->toBeTrue();
});

test('each engine has its dump tool, and no other engine has one', function (): void {
    $tools = new DumpTools;

    expect($tools->for(Engine::Postgres, btConnection('pgsql'))->name())->toBe('pg_dump')
        ->and($tools->for(Engine::MySql, btConnection('mysql'))->name())->toBe('mysqldump')
        ->and($tools->for(Engine::MariaDb, btConnection('mariadb'))->name())->toBe('mariadb-dump')
        ->and(fn () => $tools->for(Engine::Unsupported, btConnection('pgsql')))->toThrow(BackupToolUnavailable::class);
});

// --- MySQL 8.4 from a host or sidecar (owner decision on Q7) ------------------------------

/**
 * A MySqlDumpTool on an 8.4 server whose snapshot holds $rows, without opening a connection.
 *
 * @param  array<string, int>  $rows
 */
function btAdopter(array $rows = ['apps' => 2]): MySqlDumpTool
{
    return new class(btConnection('mysql'), $rows) extends MySqlDumpTool
    {
        public function __construct(Connection $connection, private array $rows)
        {
            parent::__construct($connection);
        }

        public function serverVersion(): string
        {
            return '8.4.3';
        }

        protected function inConsistentSnapshot(Closure $read): mixed
        {
            return $read();
        }

        protected function tableRows(): array
        {
            return $this->rows;
        }
    };
}

/**
 * A mysqldump-shaped file: the header values, then `apps` with its data section and two rows,
 * then $extra, then the trailer.
 */
function btDump(string $dir, string $name, string $distrib = '8.4.3', string $database = 'mozia_prod', string $server = '8.4.3', bool $whole = true, string $extra = '', bool $data = true, string $completed = '2026-11-29 10:00:00'): string
{
    $file = "{$dir}/{$name}";
    file_put_contents($file, "-- MySQL dump 10.13  Distrib {$distrib}, for Linux (x86_64)\n--\n-- Host: db    Database: {$database}\n-- ------------------------------------------------------\n-- Server version\t{$server}\n\n"
        ."/*!40101 SET NAMES utf8mb4 */;\nCREATE TABLE `apps` (\n  `id` bigint,\n  `name` varchar(255)\n);\n"
        .($data ? "\n--\n-- Dumping data for table `apps`\n--\n\nLOCK TABLES `apps` WRITE;\nINSERT INTO `apps` VALUES (1,'a),(b'),(2,'it\\'s');\nUNLOCK TABLES;\n" : '')
        .$extra
        .($whole ? "\n-- Dump completed".($completed === '' ? '' : " on {$completed}")."\n" : ''));

    return $file;
}

test('a whole dump of this database by an 8.4 client made outside is taken in and recorded as external', function (): void {
    $dir = btDir();
    $tool = btAdopter();

    $read = $tool->adopt(btDump($dir, 'sidecar.sql'), "{$dir}/database.dump", fn (): string => 'read in the snapshot');

    expect($read)->toBe('read in the snapshot')
        ->and(file_get_contents("{$dir}/database.dump"))->toBe(file_get_contents("{$dir}/sidecar.sql"))
        ->and($tool->manifest('8.4.3'))->toMatchArray(['engine' => 'mysql', 'client' => 'mysqldump', 'client_version' => '8.4.3', 'dump' => 'external']);
});

test('a dump made outside is refused unless it is whole, of this database, from this server series, by a recent client', function (string $file, string $reason): void {
    $dir = btDir();
    $rows = ['apps' => 2];
    $source = match ($file) {
        'other database' => btDump($dir, 'd.sql', database: 'someone_else'),
        'other series' => btDump($dir, 'd.sql', server: '8.0.36'),
        'old client' => btDump($dir, 'd.sql', distrib: '8.0.36'),
        'truncated' => btDump($dir, 'd.sql', whole: false),
        // QA2-DB12-1: a --databases dump switches the restore into the source database.
        'use' => btDump($dir, 'd.sql', extra: "USE `mozia_prod`;\n"),
        'create database' => btDump($dir, 'd.sql', extra: "CREATE DATABASE /*!32312 IF NOT EXISTS*/ `mozia_prod` /*!40100 DEFAULT CHARACTER SET utf8mb4 */;\n"),
        'drop database' => btDump($dir, 'd.sql', extra: "/*!40000 DROP DATABASE IF EXISTS `mozia_prod`*/;\n"),
        'drop table' => btDump($dir, 'd.sql', extra: "DROP TABLE IF EXISTS `apps`;\n"),
        // QA2-DB12-2: schema only, cut by --where, missing a table, other rows.
        'no data' => btDump($dir, 'd.sql', data: false),
        'where' => btDump($dir, 'd.sql', extra: "--\n-- WHERE:  id < 2\n--\n"),
        'missing table' => (function () use ($dir, &$rows): string {
            $rows = ['apps' => 2, 'records' => 5];

            return btDump($dir, 'd.sql');
        })(),
        'other rows' => (function () use ($dir, &$rows): string {
            $rows = ['apps' => 3];

            return btDump($dir, 'd.sql');
        })(),
        // QA2-DB12-3: the window check needs the dump's own completion time.
        'no date' => btDump($dir, 'd.sql', completed: ''),
    };

    expect(fn () => btAdopter($rows)->adopt($source, "{$dir}/database.dump", fn () => null))->toThrow(RuntimeException::class, $reason)
        ->and(is_file("{$dir}/database.dump"))->toBeFalse();
})->with([
    'another database' => ['other database', 'is of database someone_else'],
    'another server series' => ['other series', 'MySQL 8.0 server'],
    'an older client' => ['old client', 'client 8.0.36'],
    'a truncated dump' => ['truncated', 'truncated'],
    'a dump with USE (--databases)' => ['use', 'contains "USE `mozia_prod`;"'],
    'a dump with CREATE DATABASE (--databases)' => ['create database', 'contains "CREATE DATABASE'],
    'a dump with DROP DATABASE in an executable comment' => ['drop database', 'DROP DATABASE IF EXISTS'],
    'a dump with DROP TABLE (--add-drop-table)' => ['drop table', 'contains "DROP TABLE IF EXISTS `apps`;"'],
    'a schema-only dump (--no-data)' => ['no data', 'no data for apps'],
    'a dump cut with --where' => ['where', '--where'],
    'a dump missing a table' => ['missing table', 'tables missing: records'],
    'a dump with other rows' => ['other rows', 'apps has 2 row(s), 3 expected'],
    'a dump without its completion date' => ['no date', 'no completion date'],
]);

test('rows are counted per INSERT, whatever the strings hold', function (): void {
    expect(MySqlDumpInspection::tuples("(1,'a),(b'),(2,'it\\'s'),(3,NULL);"))->toBe(3)
        ->and(MySqlDumpInspection::tuples('(1,0x28292C2829);'))->toBe(1)
        ->and(MySqlDumpInspection::tuples(''))->toBe(0);

    $dir = btDir();
    $inspection = MySqlDumpInspection::of(btDump($dir, 'd.sql', extra: "CREATE TABLE `cache` (\n  `key` varchar(255)\n);\n--\n-- Dumping data for table `cache`\n--\n\n"));

    expect($inspection->tables)->toBe(['apps', 'cache'])
        ->and($inspection->dataTables)->toBe(['apps', 'cache'])
        ->and($inspection->rows)->toBe(['apps' => 2])
        ->and($inspection->unexpected)->toBeNull()
        ->and($inspection->completedAt()?->format('Y-m-d\TH:i:s\Z'))->toBe('2026-11-29T10:00:00Z');

    expect(MySqlDumpInspection::of(btDump($dir, 'p.sql', completed: '2026-11-29  9:05:07'))->completedAt()?->format('H:i:s'))->toBe('09:05:07');
});

test('the volatile cache tables need only be present', function (): void {
    $dir = btDir();
    $source = btDump($dir, 'd.sql', extra: "CREATE TABLE `cache` (\n  `key` varchar(255)\n);\n--\n-- Dumping data for table `cache`\n--\n\n");

    btAdopter(['apps' => 2, 'cache' => 7])->adopt($source, "{$dir}/database.dump", fn () => null);

    expect(is_file("{$dir}/database.dump"))->toBeTrue();
});

test('a restore is checked against the tables and rows the backup counted', function (): void {
    $restored = fn (array $rows) => new class(btConnection('mariadb'), $rows) extends MariaDbDumpTool
    {
        public function __construct(Connection $connection, private array $rows)
        {
            parent::__construct($connection);
        }

        protected function tableRows(): array
        {
            return $this->rows;
        }
    };
    $manifest = ['database' => ['tables' => ['apps' => 2, 'records' => 600000, 'cache' => 3]]];

    $restored(['apps' => 2, 'records' => 600000, 'cache' => 0])->verifyRestored($manifest);
    $restored(['apps' => 2])->verifyRestored(['database' => []]);

    expect(fn () => $restored(['apps' => 2, 'records' => 599999, 'cache' => 3])->verifyRestored($manifest))
        ->toThrow(RuntimeException::class, 'records has 599999 row(s), 600000 expected')
        ->and(fn () => $restored(['apps' => 2, 'cache' => 3])->verifyRestored($manifest))
        ->toThrow(RuntimeException::class, 'tables missing: records');
});

test('a dump completion time must lie inside the window and not ahead of this clock', function (): void {
    $start = CarbonImmutable::parse('2026-11-29 10:00:00', 'UTC');
    $now = CarbonImmutable::parse('2026-11-29 10:30:00', 'UTC');
    $at = fn (string $time): CarbonImmutable => CarbonImmutable::parse("2026-11-29 {$time}", 'UTC');

    // Inside the window, up to the allowance for clock drift.
    expect(MaintenanceWindow::completionProblem($at('10:00:00'), $start, $now))->toBeNull()
        ->and(MaintenanceWindow::completionProblem($at('10:29:00'), $start, $now))->toBeNull()
        ->and(MaintenanceWindow::completionProblem($at('10:35:00'), $start, $now))->toBeNull();

    // Before the window.
    expect(MaintenanceWindow::completionProblem($at('09:59:59'), $start, $now))->toContain('before this maintenance window began');

    // A-17-1: later than now plus the allowance -- a client ahead of UTC, whose dump from
    // before the window would otherwise look in-window.
    expect(MaintenanceWindow::completionProblem($at('10:35:01'), $start, $now))->toContain('later than now')->toContain('TZ=UTC')
        ->and(MaintenanceWindow::completionProblem($at('12:00:00'), $start, $now))->toContain('run the dump client with TZ=UTC');

    expect(MaintenanceWindow::completionProblem(null, $start, $now))->toContain('no completion time');
});

// --- QA2-DB12-10: only the line kinds the clients write ------------------------------------

/** A dump file with $body between a MySQL header (database mozia_prod) and the trailer. */
function btLines(string $dir, string $body): string
{
    $file = $dir.'/l-'.bin2hex(random_bytes(3)).'.sql';
    file_put_contents($file, "-- MySQL dump 10.13  Distrib 8.4.3, for Linux (x86_64)\n--\n-- Host: db    Database: mozia_prod\n-- ------------------------------------------------------\n-- Server version\t8.4.3\n\n"
        ."/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;\n/*!50503 SET NAMES utf8mb4 */;\n/*!40103 SET TIME_ZONE='+00:00' */;\n"
        ."CREATE TABLE `apps` (\n  `id` bigint unsigned NOT NULL AUTO_INCREMENT,\n  `name` varchar(255) DEFAULT 'a;b',\n  PRIMARY KEY (`id`)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin;\n"
        ."/*!40101 SET character_set_client = @saved_cs_client */;\n\n--\n-- Dumping data for table `apps`\n--\n\nLOCK TABLES `apps` WRITE;\n/*!40000 ALTER TABLE `apps` DISABLE KEYS */;\n"
        .$body
        ."/*!40000 ALTER TABLE `apps` ENABLE KEYS */;\nUNLOCK TABLES;\n/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;\n\n-- Dump completed on 2026-11-29 10:00:00\n");

    return $file;
}

/**
 * Mirrors MySqlDumpInspection::redactLiterals: a refused line is shown with its quoted string
 * literals collapsed to a marker, so the expected display of a refused line is built the same
 * way. A literal-free line is returned unchanged.
 */
function btRedact(string $line): string
{
    return preg_replace(["/'(?:[^']|'')*'/", '/"(?:[^"]|"")*"/'], ["'…'", '"…"'], $line) ?? $line;
}

test('the line kinds the clients write are accepted', function (): void {
    $dir = btDir();
    $mysql = MySqlDumpInspection::of(btLines($dir, "INSERT INTO `apps` VALUES (1,'x;y'),(2,0x3B);\n"));

    expect($mysql->unexpected)->toBeNull()
        ->and($mysql->rows)->toBe(['apps' => 2]);

    // MariaDB 11.4: the sandbox line first, `set autocommit=0;` / `commit;` around the data.
    file_put_contents("{$dir}/maria.sql", "/*M!999999\\- enable the sandbox mode */ \n-- MariaDB dump 10.19-11.4.4-MariaDB, for Linux (x86_64)\n--\n/*M!100616 SET @OLD_NOTE_VERBOSITY=@@NOTE_VERBOSITY, NOTE_VERBOSITY=0 */;\n"
        ."CREATE TABLE `apps` (\n  `id` bigint\n) ENGINE=InnoDB;\n--\n-- Dumping data for table `apps`\n--\n\nLOCK TABLES `apps` WRITE;\nset autocommit=0;\nINSERT INTO `apps` VALUES (1);\nUNLOCK TABLES;\ncommit;\n\n-- Dump completed on 2026-11-29 10:00:00\n");
    expect(MySqlDumpInspection::of("{$dir}/maria.sql")->unexpected)->toBeNull();
});

test('mariadb-dump 10.11 / 11.4 output, with one tuple per line after VALUES, is read whole (F2)', function (): void {
    $dir = btDir();
    $token = str_repeat('ab', 32);
    file_put_contents("{$dir}/maria-rows.sql", "/*M!999999\\- enable the sandbox mode */ \n"
        ."-- MariaDB dump 10.19-11.4.13-MariaDB, for debian-linux-gnu (x86_64)\n--\n-- Host: 127.0.0.1    Database: mozia_prod\n"
        ."-- ------------------------------------------------------\n-- Server version\t11.4.13-MariaDB-ubu2404\n\n"
        ."/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;\n/*!40101 SET NAMES utf8mb4 */;\n"
        ."/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;\n/*!40103 SET TIME_ZONE='+00:00' */;\n"
        ."/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;\n"
        ."/*M!100616 SET @OLD_NOTE_VERBOSITY=@@NOTE_VERBOSITY, NOTE_VERBOSITY=0 */;\n\n"
        ."--\n-- Table structure for table `apps`\n--\n\n/*!40101 SET @saved_cs_client     = @@character_set_client */;\n/*!40101 SET character_set_client = utf8mb4 */;\n"
        ."CREATE TABLE `apps` (\n  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n  `name` varchar(255) NOT NULL,\n  `settings` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`settings`)),\n  PRIMARY KEY (`id`)\n) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;\n"
        ."/*!40101 SET character_set_client = @saved_cs_client */;\n\n"
        ."--\n-- Dumping data for table `apps`\n--\n\nLOCK TABLES `apps` WRITE;\n/*!40000 ALTER TABLE `apps` DISABLE KEYS */;\nset autocommit=0;\n"
        ."INSERT INTO `apps` VALUES\n(1,'Alpha','{\\\"a\\\":\\\"x),(y;z\\\"}'),\n(2,'Beta – ü',NULL);\n"
        ."/*!40000 ALTER TABLE `apps` ENABLE KEYS */;\nUNLOCK TABLES;\ncommit;\n\n"
        ."--\n-- Table structure for table `maintenance_windows`\n--\n\n"
        ."CREATE TABLE `maintenance_windows` (\n  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n  `token` char(64) NOT NULL,\n  PRIMARY KEY (`id`)\n) ENGINE=InnoDB;\n\n"
        ."--\n-- Dumping data for table `maintenance_windows`\n--\n\nLOCK TABLES `maintenance_windows` WRITE;\nset autocommit=0;\n"
        ."INSERT INTO `maintenance_windows` VALUES\n(1,'{$token}');\nUNLOCK TABLES;\ncommit;\n\n"
        ."--\n-- Table structure for table `migrations`\n--\n\n"
        ."CREATE TABLE `migrations` (\n  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,\n  `migration` varchar(255) NOT NULL,\n  PRIMARY KEY (`id`)\n) ENGINE=InnoDB;\n\n"
        ."--\n-- Dumping data for table `migrations`\n--\n\nLOCK TABLES `migrations` WRITE;\nset autocommit=0;\nUNLOCK TABLES;\ncommit;\n"
        ."/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;\n/*M!100616 SET NOTE_VERBOSITY=@OLD_NOTE_VERBOSITY */;\n\n-- Dump completed on 2026-11-29 22:43:01\n");

    $inspection = MySqlDumpInspection::of("{$dir}/maria-rows.sql", 'maintenance_windows');

    expect($inspection->unexpected)->toBeNull()
        ->and($inspection->tables)->toBe(['apps', 'maintenance_windows', 'migrations'])
        ->and($inspection->dataTables)->toBe(['apps', 'maintenance_windows', 'migrations'])
        ->and($inspection->rows)->toBe(['apps' => 2, 'maintenance_windows' => 1])
        ->and($inspection->tokens)->toBe([$token])
        ->and($inspection->isComplete())->toBeTrue();

    // The mysqldump form and a first tuple on the VALUES line count the same.
    $mixed = MySqlDumpInspection::of(btLines($dir, "INSERT INTO `apps` VALUES (1,'a'),(2,'b'),\n(3,'c'),\n(4,'d');\n"));
    expect($mixed->unexpected)->toBeNull()
        ->and($mixed->rows)->toBe(['apps' => 4]);
});

test('the image\'s mariadb-dump 11.8 autocommit save and restore SETs are accepted, exactly (F2 rc2)', function (): void {
    $dir = btDir();
    $inspection = MySqlDumpInspection::of(btLines($dir, "SET @OLD_AUTOCOMMIT=@@AUTOCOMMIT, @@AUTOCOMMIT=0;\nINSERT INTO `apps` VALUES\n(1,'a'),\n(2,'b');\nCOMMIT;\nSET AUTOCOMMIT=@OLD_AUTOCOMMIT;\nSET @@AUTOCOMMIT=@OLD_AUTOCOMMIT;\nset autocommit=0;\ncommit;\n"));

    expect($inspection->unexpected)->toBeNull()
        ->and($inspection->unexpectedLines)->toBe([])
        ->and($inspection->rows)->toBe(['apps' => 2]);
});

test('any other plain SET or COMMIT refuses the dump', function (string $set): void {
    $inspection = MySqlDumpInspection::of(btLines(btDir(), $set."\n"));

    expect($inspection->unexpected)->toBe(mb_strimwidth(btRedact($set), 0, 80, '...'));
})->with([
    'NAMES sjis' => ['SET NAMES sjis;'],
    'a backslash-free SQL mode' => ["SET SQL_MODE='NO_BACKSLASH_ESCAPES';"],
    'autocommit saved with another setting' => ["SET @OLD_AUTOCOMMIT=@@AUTOCOMMIT, @@AUTOCOMMIT=0, SQL_MODE='ANSI_QUOTES';"],
    'autocommit from a user variable of another name' => ['SET AUTOCOMMIT=@x;'],
    'a statement after the restore SET' => ['SET AUTOCOMMIT=@OLD_AUTOCOMMIT;DROP DATABASE mozia_prod;'],
    'a global setting' => ['SET GLOBAL AUTOCOMMIT=@OLD_AUTOCOMMIT;'],
    'COMMIT in mixed case (only commit; and COMMIT; exactly)' => ['Commit;'],
    'COMMIT with a statement after it' => ['COMMIT;DROP DATABASE mozia_prod;'],
    'COMMIT WORK' => ['COMMIT WORK;'],
]);

test('every distinct unknown line is listed, up to ten, the first one first', function (): void {
    $inspection = MySqlDumpInspection::of(btLines(btDir(), "SET NAMES sjis;\nDROP TABLE `apps`;\nSET NAMES sjis;\n"));

    expect($inspection->unexpected)->toBe('SET NAMES sjis;')
        ->and($inspection->unexpectedLines)->toBe(['SET NAMES sjis;', 'DROP TABLE `apps`;']);
});

test('a tuple line of a multi-line INSERT holds tuples only, and the INSERT must end', function (string $body, string $shown): void {
    $inspection = MySqlDumpInspection::of(btLines(btDir(), $body));

    expect($inspection->unexpected)->not->toBeNull()
        ->and($inspection->unexpected)->toContain(btRedact($shown));
})->with([
    'a statement after the last tuple' => ["INSERT INTO `apps` VALUES\n(1,'a');DROP DATABASE mozia_prod;\n", "(1,'a');DROP DATABASE"],
    'a statement instead of a tuple' => ["INSERT INTO `apps` VALUES\nDROP DATABASE mozia_prod;\n", 'DROP DATABASE'],
    'a tuple line without its terminator' => ["INSERT INTO `apps` VALUES\n(1,'a')\n", "(1,'a')"],
    'an INSERT for a table the dump did not create' => ["INSERT INTO `users` VALUES\n(1);\n", 'INSERT INTO `users`'],
]);

test('the backup names a line it does not know instead of reporting missing rows', function (): void {
    $source = file_get_contents((new ReflectionClass(\App\Support\Backup\Tools\MySqlFamilyDumpTool::class))->getFileName());

    expect($source)->toContain('which is not a line Mozia knows {$this->dumpBinary()} to write');
});

test('any other line refuses the dump', function (string $body, string $shown): void {
    $inspection = MySqlDumpInspection::of(btLines(btDir(), $body));

    expect($inspection->unexpected)->not->toBeNull()
        ->and($inspection->unexpected)->toContain($shown);
})->with([
    'a statement after an INSERT on its line' => ["INSERT INTO `apps` VALUES (1,'a');DROP DATABASE mozia_prod;\n", 'INSERT INTO `apps`'],
    'a statement after a plain comment' => ["/* note */ DROP DATABASE mozia_prod;\n", '/* note */ DROP DATABASE'],
    'a statement split across lines' => ["DROP\nDATABASE mozia_prod;\n", 'DROP'],
    'an INSERT into a table the dump did not create' => ["INSERT INTO `users` VALUES (1);\n", 'INSERT INTO `users`'],
    'an INSERT with an expression' => ["INSERT INTO `apps` VALUES (1,(SELECT 2));\n", 'INSERT INTO `apps`'],
    'two statements in an executable SET' => ["/*!40101 SET NAMES utf8mb4; DROP TABLE apps */;\n", 'SET NAMES utf8mb4; DROP'],
    'a comment marker without a space' => ["--x\n", '--x'],
    'a DELIMITER block (routines, triggers)' => ["DELIMITER ;;\n", 'DELIMITER'],
    'USE' => ["USE `mozia_prod`;\n", 'USE `mozia_prod`;'],
]);

test('a CREATE TABLE block must end, and a definition line holds no statement', function (): void {
    $dir = btDir();

    file_put_contents("{$dir}/inner.sql", "-- MySQL dump 10.13  Distrib 8.4.3\nCREATE TABLE `apps` (\n  `id` bigint); DROP DATABASE x; CREATE TABLE `y` (\n);\n-- Dump completed on 2026-11-29 10:00:00\n");
    expect(MySqlDumpInspection::of("{$dir}/inner.sql")->unexpected)->toContain('DROP DATABASE x');

    file_put_contents("{$dir}/open.sql", "-- MySQL dump 10.13  Distrib 8.4.3\nCREATE TABLE `apps` (\n  `id` bigint\n");
    expect(MySqlDumpInspection::of("{$dir}/open.sql")->unexpected)->toBe('a CREATE TABLE statement that never ends');
});

test('the maintenance-window tokens are read from that table\'s rows only', function (): void {
    $dir = btDir();
    $token = str_repeat('ab', 32);
    $other = str_repeat('cd', 32);
    file_put_contents("{$dir}/t.sql", "-- MySQL dump 10.13  Distrib 8.4.3\n"
        ."CREATE TABLE `apps` (\n  `name` varchar(64)\n);\n--\n-- Dumping data for table `apps`\n--\nINSERT INTO `apps` VALUES ('{$other}');\n"
        ."CREATE TABLE `maintenance_windows` (\n  `id` tinyint unsigned NOT NULL,\n  `token` char(64) NOT NULL,\n  `started_at` datetime NOT NULL\n);\n--\n-- Dumping data for table `maintenance_windows`\n--\n"
        ."INSERT INTO `maintenance_windows` VALUES (1,'{$token}','2026-11-29 10:00:00');\n-- Dump completed on 2026-11-29 10:00:00\n");

    expect(MySqlDumpInspection::of("{$dir}/t.sql", MaintenanceWindow::TABLE)->tokens)->toBe([$token])
        ->and(MySqlDumpInspection::of("{$dir}/t.sql")->tokens)->toBe([]);
});

// --- QA2-DB12-11: lexed as MySQL would, every line ending neutral -------------------------

test('strings with every escape the clients write are read whole', function (): void {
    $inspection = MySqlDumpInspection::of(btLines(btDir(), "INSERT INTO `apps` VALUES (1,'it''s'),(2,'a\\\\'),(3,'x;y'),(4,'\\''),(5,'-- #/*\"');\n"));

    expect($inspection->unexpected)->toBeNull()
        ->and($inspection->rows)->toBe(['apps' => 5]);
});

test('a line that leaves a string, identifier or comment open, or uses another quoting, refuses the dump', function (string $body, string $shown): void {
    $inspection = MySqlDumpInspection::of(btLines(btDir(), $body));

    expect($inspection->unexpected)->not->toBeNull()
        ->and($inspection->unexpected)->toContain($shown);
})->with([
    'a string left open, continued by a comment line' => ["INSERT INTO `apps` VALUES (1,'x);\n-- ');USE `production`;DROP TABLE `records`;\n", "VALUES (1,'x);"],
    'a string ended by a trailing backslash' => ["INSERT INTO `apps` VALUES (1,'x\\\n');DROP TABLE `records`;\n", "VALUES (1,'x\\"],
    'a double-quoted string' => ["INSERT INTO `apps` VALUES (1,\"x);\n\");DROP TABLE `records`;\n", 'VALUES (1,"x);'],
    'a comment opened here and closed on a later line' => ["INSERT INTO `apps` VALUES (1);/*\n*/ DROP TABLE `records`;\n", 'VALUES (1);/*'],
    'a # comment after a statement' => ["INSERT INTO `apps` VALUES (1); # ';DROP TABLE `records`;\n", 'VALUES (1); #'],
    'a # comment line' => ["# DROP TABLE `records`;\n", '# DROP TABLE'],
    'a comment close with no opening' => ["/*!40101 SET NAMES utf8mb4 */ */;\n", 'SET NAMES utf8mb4 */ */;'],
    'a backslash outside a string' => ["INSERT INTO `apps` VALUES (\\N);\n", 'VALUES (\\N);'],
    'an identifier left open' => ["LOCK TABLES `apps WRITE;\n", 'LOCK TABLES `apps WRITE;'],
]);

// --- QA2-DB12-12, -13: exact SETs; nothing hidden in comment bodies -----------------------

test('every SET line mysqldump 8.4 and mariadb-dump 10.11 / 11.4 write is accepted', function (): void {
    $sets = implode("\n", [
        '/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;',
        '/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;',
        '/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;',
        '/*!50503 SET NAMES utf8mb4 */;',
        '/*!40101 SET NAMES utf8 */;',
        '/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;',
        "/*!40103 SET TIME_ZONE='+00:00' */;",
        '/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;',
        '/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;',
        "/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;",
        '/*M!100616 SET @OLD_NOTE_VERBOSITY=@@NOTE_VERBOSITY, NOTE_VERBOSITY=0 */;',
        '/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;',
        '/*!40101 SET @saved_cs_client     = @@character_set_client */;',
        '/*!50503 SET character_set_client = utf8mb4 */;',
        '/*!40101 SET character_set_client = @saved_cs_client */;',
        '/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;',
        '/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;',
        '/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;',
        '/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;',
        '/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;',
        '/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;',
        '/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;',
        '/*M!100616 SET NOTE_VERBOSITY=@OLD_NOTE_VERBOSITY */;',
        '/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;',
    ])."\n";

    expect(MySqlDumpInspection::of(btLines(btDir(), $sets."INSERT INTO `apps` VALUES (-1,'a'),(2,'b');\n"))->unexpected)->toBeNull();
});

test('a SET that changes how strings lex smuggles nothing past the inspection', function (): void {
    // Under NO_BACKSLASH_ESCAPES the string ends at \', and USE and DROP TABLE run; the
    // inspection, which honours \', would read one harmless string. The SET is refused.
    $inspection = MySqlDumpInspection::of(btLines(btDir(), "/*!40101 SET SQL_MODE='NO_BACKSLASH_ESCAPES' */;\nINSERT INTO `apps` VALUES (1,'x\\');USE `production`;DROP TABLE `records`;-- ');\n"));

    expect($inspection->unexpected)->toContain("SET SQL_MODE='…'");
});

test('any other SET refuses the dump', function (string $set): void {
    $inspection = MySqlDumpInspection::of(btLines(btDir(), $set."\n"));

    // The refusal quotes the line cut to 80 characters, with string literals redacted.
    expect($inspection->unexpected)->toBe(mb_strimwidth(btRedact($set), 0, 80, '...'));
})->with([
    'SQL_MODE NO_BACKSLASH_ESCAPES' => ["/*!40101 SET SQL_MODE='NO_BACKSLASH_ESCAPES' */;"],
    'SQL_MODE saved, then another mode' => ["/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='ANSI_QUOTES' */;"],
    'NAMES sjis' => ['/*!40101 SET NAMES sjis */;'],
    'NAMES gbk' => ['/*!40101 SET NAMES gbk */;'],
    'NAMES big5' => ['/*!50503 SET NAMES big5 */;'],
    'character_set_client sjis' => ['/*!50503 SET character_set_client = sjis */;'],
    'another time zone' => ["/*!40103 SET TIME_ZONE='+01:00' */;"],
    'a user variable' => ['/*!40101 SET @x=1 */;'],
    'SQL_MODE from a user variable' => ['/*!40101 SET SQL_MODE=@x */;'],
    'checks left on' => ['/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=1 */;'],
]);

test('an executable comment body or a line with a quote, #, backslash, -- or nested comment refuses the dump', function (string $line): void {
    $inspection = MySqlDumpInspection::of(btLines(btDir(), $line."\n"));

    expect($inspection->unexpected)->toBe(btRedact($line));
})->with([
    'a double quote in a comment body' => ['/*!40101 SET NAMES "utf8mb4" */;'],
    'a # in a comment body' => ['/*!40101 SET NAMES utf8mb4 # */;'],
    'a backslash in a comment body' => ['/*!40101 SET NAMES utf8mb4 \\ */;'],
    'a -- comment in a comment body' => ['/*!40101 SET NAMES utf8mb4 -- */;'],
    'a nested comment in a comment body' => ['/*!40101 SET NAMES utf8mb4 /* x */;'],
    'a -- comment after a statement' => ["INSERT INTO `apps` VALUES (1,'a'); -- ');DROP TABLE `records`;"],
    'a -- comment at the end of a line' => ['LOCK TABLES `apps` WRITE;--'],
]);

test('"--" is a whole-line comment only where the server and the client agree', function (): void {
    $dir = btDir();

    // Mid-line: refused, whichever control character follows.
    foreach (["\x01", "\x0B", "\x1F", "\x7F", "\t"] as $control) {
        $line = "INSERT INTO `apps` VALUES (1,'a');--{$control}');DROP TABLE `records`;";

        expect(MySqlDumpInspection::of(btLines($dir, $line."\n"))->unexpected)->toBe(mb_strimwidth(btRedact(trim($line)), 0, 80, '...'));
    }

    // At the start of a line: a comment only after a space, tab, vertical tab, form feed or
    // nothing, which the mysql client also reads as a comment.
    expect(MySqlDumpInspection::of(btLines($dir, "-- a comment\n--\ta comment\n--\x0Ba comment\n--\x0Ca comment\n--\n"))->unexpected)->toBeNull();

    // A minus sign before a digit is not a comment.
    expect(MySqlDumpInspection::of(btLines($dir, "INSERT INTO `apps` VALUES (--1,'a');\n"))->unexpected)->toBeNull();
});

test('"--" then another control character at the start of a line refuses the dump (QA2-DB12-14)', function (string $line): void {
    // The server reads a comment, but the mysql client's line splitter does not, and would
    // run the client command in it: \u switches the database, \! runs a shell command.
    expect(MySqlDumpInspection::of(btLines(btDir(), $line."\n"))->unexpected)->toBe(mb_strimwidth(trim($line), 0, 80, '...'));
})->with([
    'a \u (use) after \x01' => ["--\x01 \\u production"],
    'a \! (system) after \x01' => ["--\x01 \\! touch /tmp/owned"],
    '\x01 alone' => ["--\x01 not a statement"],
    '\x7F alone' => ["--\x7F"],
    '\x1F' => ["--\x1F \\u production"],
]);

test('the restore client must have every safety option; none is dropped', function (): void {
    $mysql = fn () => new class(btConnection('mysql')) extends MySqlDumpTool
    {
        public function serverVersion(): string
        {
            return '8.4.3';
        }
    };
    $mariadb = fn () => new class(btConnection('mariadb')) extends MariaDbDumpTool
    {
        public function serverVersion(): string
        {
            return '11.4.4-MariaDB';
        }
    };
    $oracle = ['mysqldump' => 'mysqldump  Ver 8.4.2 for Linux (MySQL Community Server - GPL)', 'mysql' => 'mysql  Ver 8.4.2 for Linux (MySQL Community Server - GPL)'];
    $maria = ['mariadb-dump' => 'mariadb-dump from 11.4.1-MariaDB, client 10.19 for Linux', 'mariadb' => 'mariadb from 11.4.1-MariaDB, client 15.2 for Linux'];

    // A MySQL client before 8.4.3 has no --system-command.
    config(['mozia.backup.mysql_bin_dir' => btBinaryVersions($oracle, '  --binary-mode  --batch')]);
    expect(fn () => $mysql()->ensureUsable())->toThrow(BackupToolUnavailable::class, 'has no --system-command option');

    // A MariaDB client before 10.11.8 / 11.4.2 has no --sandbox.
    config(['mozia.backup.mariadb_bin_dir' => btBinaryVersions($maria, '  --binary-mode  --batch')]);
    expect(fn () => $mariadb()->ensureUsable())->toThrow(BackupToolUnavailable::class, 'has no --sandbox option');

    // Neither --binary-mode.
    config(['mozia.backup.mariadb_bin_dir' => btBinaryVersions($maria, '  --sandbox')]);
    expect(fn () => $mariadb()->ensureUsable())->toThrow(BackupToolUnavailable::class, 'has no --binary-mode option');

    // A similar name is not the option.
    config(['mozia.backup.mysql_bin_dir' => btBinaryVersions($oracle, '  --binary-mode  --skip-system-command-x')]);
    expect(fn () => $mysql()->ensureUsable())->toThrow(BackupToolUnavailable::class, 'has no --system-command option');
});

/*
 * N-22-1: G15's sidecar restore repeats the restore client's init command as text, so it
 * cannot drift from the constant mozia:restore uses. Read from the script, not at gate
 * time. G15's MySQL path comes from feat/db-docker-01: this holds once both are merged.
 */
test('the G15 sidecar restore starts the client exactly as mozia:restore does', function (): void {
    $script = (string) file_get_contents(base_path('scripts/qualification/g15-docker-runtime.sh'));

    expect(preg_match_all('/"--init-command=([^"]*)"/', $script, $m))->toBe(1)
        ->and($m[1][0])->toBe(MySqlDumpTool::RESTORE_INIT_COMMAND)
        ->and($m[1][0])->toContain("sql_mode='".MySqlDumpTool::RESTORE_SQL_MODE."'")
        ->and($script)->toContain('--default-character-set=utf8mb4');

    // And with the client's own commands turned off (QA2-DB12-14): the sidecar restore uses
    // the MySQL flag list, defined once in the script.
    expect($script)->toMatch('/sidecar mysql --defaults-extra-file=\S+ \$RESTORE_SAFETY_MYSQL /');
});

/*
 * QA2-DB12-14: every script that runs a restore client defines the hardening flags per engine,
 * exactly as Core's constants (G8 and G15 for their preflight and restores, staging for its
 * restore). Read from the scripts; they come from feat/db-docker-01.
 */
test('the scripts harden the restore client exactly as mozia:restore does, per engine', function (): void {
    $mysql = implode(' ', MySqlDumpTool::RESTORE_SAFETY);
    $mariadb = implode(' ', MariaDbDumpTool::RESTORE_SAFETY);

    foreach (['scripts/qualification/g8-backup-restore.sh', 'scripts/qualification/g15-docker-runtime.sh'] as $path) {
        $script = (string) file_get_contents(base_path($path));

        expect($script)->toContain("\nRESTORE_SAFETY_MYSQL=\"{$mysql}\"\n")
            ->and($script)->toContain("\nRESTORE_SAFETY_MARIADB=\"{$mariadb}\"\n");
    }

    $staging = (string) file_get_contents(base_path('scripts/backup-restore.sh'));

    expect($staging)->toContain("restore_safety=\"{$mysql}\"")
        ->and($staging)->toContain("restore_safety=\"{$mariadb}\"");
});

test('an unexpected dump line redacts string literals before it is shown (backup diagnostic disclosure)', function (): void {
    $dir = sys_get_temp_dir().'/mozia-bt-'.bin2hex(random_bytes(4));
    mkdir($dir, 0700, true);
    $secret = 'TOPSECRET-abc123@example.com';

    $inspection = MySqlDumpInspection::of(
        btLines($dir, "DELETE FROM `apps` WHERE token = '{$secret}';\n"),
    );

    expect($inspection->unexpected)->not->toBeNull()
        ->and($inspection->unexpected)->not->toContain($secret)
        ->and($inspection->unexpected)->toContain('…')
        ->and(implode('', $inspection->unexpectedLines))->not->toContain($secret);
});
