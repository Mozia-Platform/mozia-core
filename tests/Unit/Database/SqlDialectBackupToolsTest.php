<?php

use App\Support\Backup\Tools\BackupToolUnavailable;
use App\Support\Backup\Tools\DumpTools;
use App\Support\Backup\Tools\MariaDbDumpTool;
use App\Support\Backup\Tools\MySqlDumpTool;
use App\Support\Backup\Tools\PgDumpTool;
use App\Support\Database\Dialect\Engine;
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
    $dir = btDir();

    foreach ($tools as $tool) {
        file_put_contents("{$dir}/{$tool}", "#!/bin/sh\necho '{$version}'\n");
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
    $common = ['--single-transaction', '--routines', '--triggers', '--hex-blob', '--default-character-set=utf8mb4', '--no-tablespaces'];

    expect($mysql->dumpCommand('/opt/mysql/bin/mysqldump', '/tmp/opts', '/b/database.dump'))
        ->toBe(['/opt/mysql/bin/mysqldump', '--defaults-extra-file=/tmp/opts', ...$common, '--set-gtid-purged=OFF', '--result-file=/b/database.dump', 'mozia_prod'])
        ->and($mariadb->dumpCommand('/usr/bin/mariadb-dump', '/tmp/opts', '/b/database.dump'))
        ->toBe(['/usr/bin/mariadb-dump', '--defaults-extra-file=/tmp/opts', ...$common, '--result-file=/b/database.dump', 'mozia_prod'])
        ->and($mariadb->restoreCommand('/usr/bin/mariadb', '/tmp/opts'))
        ->toBe(['/usr/bin/mariadb', '--defaults-extra-file=/tmp/opts', '--default-character-set=utf8mb4', 'mozia_prod'])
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
    $body = "\n/*!40101 SET NAMES utf8mb4 */;\nCREATE TABLE `apps` (\n  `id` bigint\n);\nCREATE TABLE `records` (\n  `id` bigint\n);\n\n-- Dump completed on 2026-11-29  0:00:00\n";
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

    config(['mozia.backup.mysql_bin_dir' => btBinaries(['mysqldump', 'mysql'], 'mysqldump  Ver 8.4.3 for Linux (MySQL Community Server - GPL)')]);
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

/** A MySqlDumpTool on an 8.4 server that reads without opening a connection. */
function btAdopter(): MySqlDumpTool
{
    return new class(btConnection('mysql')) extends MySqlDumpTool
    {
        public function serverVersion(): string
        {
            return '8.4.3';
        }

        protected function readInSnapshot(Closure $read): mixed
        {
            return $read();
        }
    };
}

/** A mysqldump-shaped file with the given header values. */
function btDump(string $dir, string $name, string $distrib = '8.4.3', string $database = 'mozia_prod', string $server = '8.4.3', bool $whole = true): string
{
    $file = "{$dir}/{$name}";
    file_put_contents($file, "-- MySQL dump 10.13  Distrib {$distrib}, for Linux (x86_64)\n--\n-- Host: db    Database: {$database}\n-- ------------------------------------------------------\n-- Server version\t{$server}\n\nCREATE TABLE `apps` (\n  `id` bigint\n);\n".($whole ? "\n-- Dump completed on 2026-11-29 10:00:00\n" : ''));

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
    $source = match ($file) {
        'other database' => btDump($dir, 'd.sql', database: 'someone_else'),
        'other series' => btDump($dir, 'd.sql', server: '8.0.36'),
        'old client' => btDump($dir, 'd.sql', distrib: '8.0.36'),
        'truncated' => btDump($dir, 'd.sql', whole: false),
    };

    expect(fn () => btAdopter()->adopt($source, "{$dir}/database.dump", fn () => null))->toThrow(RuntimeException::class, $reason)
        ->and(is_file("{$dir}/database.dump"))->toBeFalse();
})->with([
    'another database' => ['other database', 'is of database someone_else'],
    'another server series' => ['other series', 'MySQL 8.0 server'],
    'an older client' => ['old client', 'client 8.0.36'],
    'a truncated dump' => ['truncated', 'truncated'],
]);
