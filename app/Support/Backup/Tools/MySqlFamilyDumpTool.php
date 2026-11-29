<?php

namespace App\Support\Backup\Tools;

use App\Support\Backup\MaintenanceWindow;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use PDO;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * MySQL 8.4 and MariaDB 10.11 / 11.4 backups (Stage 2 DB-12, inventory O3-O5).
 *
 * The dump is the engine's own client -- mysqldump for MySQL, mariadb-dump for MariaDB --
 * found in a configured directory (MOZIA_MYSQL_BIN_DIR, MOZIA_MARIADB_BIN_DIR) or on PATH.
 * A client is used only when its --version says it is that engine's client, of the server's
 * series or newer: a MariaDB binary named mysqldump, or an older client, is refused with
 * what to do instead. The directory may hold wrapper scripts that run the tools elsewhere
 * (a sidecar, a host binary); they pass the same checks.
 *
 * Credentials reach the client in a temporary option file (mode 0600, in a 0700 directory
 * under storage/, removed afterwards and at shutdown; files a killed run left behind are
 * swept on the next run), never on the command line, where `ps` would show them.
 *
 * Every dump, made here or outside, is read in full (MySqlDumpInspection) and must hold
 * exactly this database: every table it has, with its data and the same number of rows as
 * the consistent snapshot taken with it, and no statement that could reach another
 * database or drop anything (QA2-DB12-1, -2). The row counts go into the manifest, and a
 * restore is checked against them.
 *
 * Where no compatible client can run here -- MySQL 8.4 in the official image, which is
 * musl-based while Oracle's client needs glibc (owner decision on Q7) -- the dump is made
 * outside, by the official client on a host or in a sidecar, and adopt() takes it in: it is
 * checked to be a whole dump of this database as it is now, by a client of the server's
 * series, finished after maintenance mode began (the command checks that against
 * MaintenanceWindow), and recorded like any other.
 *
 * Two differences from PostgreSQL, both stated where they matter:
 *  - the dump takes its own InnoDB snapshot, which cannot be shared, so the file list is read
 *    in a separate consistent snapshot just before it. That is exact only when nothing
 *    writes, so backups need maintenance mode (no --online);
 *  - a dump is SQL with DDL, which MySQL and MariaDB commit as they go, so a failed restore
 *    can leave part of the backup in the target.
 */
abstract class MySqlFamilyDumpTool implements DatabaseDumpTool
{
    /** @var array{dump: string, client: string, version: string}|null */
    protected ?array $tools = null;

    /** The client version a dump made outside named in its header, once adopted. */
    protected ?string $adoptedClientVersion = null;

    /** @var array<string, int>|null rows per base table, from the snapshot taken with the dump */
    protected ?array $snapshotRows = null;

    /** @var array<string, MySqlDumpInspection> */
    protected array $inspections = [];

    /**
     * Tables whose rows may change while the site is down (the database cache driver), so
     * only their presence is compared, not their row count. maintenance_windows is counted
     * like any other table: its rows change only at `down` and `up`.
     */
    public const VOLATILE_TABLES = ['cache', 'cache_locks'];

    public function __construct(protected Connection $connection) {}

    /** mysqldump or mariadb-dump. */
    abstract protected function dumpBinary(): string;

    /** mysql or mariadb. */
    abstract protected function clientBinary(): string;

    /** The configured tool directory, or '' to search PATH. */
    abstract protected function binDir(): string;

    /** The environment variable that sets binDir(). */
    abstract protected function binDirVariable(): string;

    /**
     * The client's version (x.y.z) from its --version output, or null when it is not this
     * engine's client.
     */
    abstract public function clientVersion(string $versionOutput): ?string;

    /** Whether the first lines of a dump are this engine's dump header. */
    abstract public function isDumpHeader(string $head): bool;

    /** The client version (x.y.z) a dump's header names, or null. */
    abstract public function headerClientVersion(string $head): ?string;

    /**
     * Options only this engine's dump client takes.
     *
     * @return list<string>
     */
    abstract protected function engineDumpOptions(): array;

    /** What to install, in one or two sentences, when no usable client is found. */
    abstract protected function installAdvice(): string;

    /**
     * Restore-client options that turn off its own commands (QA2-DB12-14): a dump line the
     * client reads as a command (\u, \!) must never run. Each must exist in the client, which
     * tools() checks; none is ever dropped.
     *
     * @return list<string>
     */
    abstract public function restoreSafetyOptions(): array;

    /** The client releases that have every restoreSafetyOptions() option, for the refusal. */
    abstract protected function restoreSafetyMinimum(): string;

    /**
     * Option-file lines for a connection without a CA. The application's own connection
     * (PDO, mysqlnd) uses TLS only when MYSQL_ATTR_SSL_CA is set; the client must reach the
     * server the same way rather than fail where the application works.
     *
     * @return list<string>
     */
    abstract protected function withoutCaOptions(): array;

    public function name(): string
    {
        return $this->dumpBinary();
    }

    public function supportsOnline(): bool
    {
        return false;
    }

    public function ensureUsable(): void
    {
        $this->tools();
    }

    public function describe(): string
    {
        return $this->dumpBinary().' '.$this->tools()['version'];
    }

    public function capture(string $file, Closure $read): mixed
    {
        $tools = $this->tools();
        $result = $this->readInSnapshot($read);

        $this->withOptionFile(fn (string $options): string => $this->run(
            $this->dumpCommand($tools['dump'], $options, $file),
            $this->dumpBinary(),
        ));

        // The dump took its own snapshot; in maintenance mode it must hold the same rows. A
        // line the inspection does not know is named here, not left to surface as missing rows.
        $inspection = MySqlDumpInspection::of($file, MaintenanceWindow::TABLE);

        if ($inspection->unexpected !== null) {
            // Every distinct unknown line (up to 10), so one run shows all a new client writes.
            $lines = '"'.implode('", "', $inspection->unexpectedLines ?: [$inspection->unexpected]).'"';

            throw new RuntimeException("The dump just made contains {$lines}, which is not a line Mozia knows {$this->dumpBinary()} to write.");
        }

        $this->ensureCovers($inspection, 'The dump just made');

        return $result;
    }

    /**
     * The checks a dump made outside must pass before anything is written: a whole dump by
     * this engine's client, with nothing a restore must not run, of this database, from
     * this server's series, by a client of that series or newer, with a completion date.
     */
    public function inspectExternal(string $source): MySqlDumpInspection
    {
        $key = (string) realpath($source).'|'.@filemtime($source).'|'.@filesize($source);

        if (isset($this->inspections[$key])) {
            return $this->inspections[$key];
        }

        $inspection = $this->readable($source);
        $label = $this->engine()->label();

        $database = preg_match('/^-- Host: .*\bDatabase: (\S+)/m', $inspection->head, $m) === 1 ? $m[1] : null;

        if ($database !== $this->database()) {
            throw new RuntimeException('The dump is of database '.($database ?? '(not named in its header)').", not {$this->database()}.");
        }

        $server = $this->series($this->serverVersion());
        $dumped = preg_match('/^-- Server version\s+(\S+)/m', $inspection->head, $m) === 1 ? $this->series($m[1]) : null;

        if ($dumped !== $server) {
            throw new RuntimeException("The dump comes from a {$label} ".($dumped ?? 'unknown')." server; this one is {$server}. Dump this server.");
        }

        $client = $this->headerClientVersion($inspection->head);

        if ($client === null || version_compare($this->series($client) ?? '0', (string) $server, '<')) {
            throw new RuntimeException('The dump was made by '.($client === null ? 'an unknown client' : "client {$client}").", not a {$label} client of the {$server} series or newer. ".$this->installAdvice());
        }

        if ($inspection->completedAt() === null) {
            throw new RuntimeException('The dump has no completion date ("-- Dump completed on ..."), so it cannot be shown to come from the maintenance window. Make it without --skip-dump-date.');
        }

        return $this->inspections[$key] = $inspection;
    }

    /**
     * Take in a dump made outside, by this engine's official client (a host or sidecar),
     * instead of running a client here: check it, run $read in a consistent snapshot, and
     * copy the dump to $file. Nothing is written to $file unless every check passes.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    public function adopt(string $source, string $file, Closure $read): mixed
    {
        $inspection = $this->inspectExternal($source);
        $client = (string) $this->headerClientVersion($inspection->head);

        $result = $this->readInSnapshot($read);
        $this->ensureCovers($inspection, 'The dump', ' Was it made before maintenance mode began, or with --where, --ignore-table or a table list?');

        if (! @copy($source, $file)) {
            throw new RuntimeException("Cannot copy {$source} into the backup.");
        }

        $this->adoptedClientVersion = $client;

        return $result;
    }

    /**
     * Run $read in one consistent snapshot. Not inside an open transaction: START
     * TRANSACTION would commit it.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    protected function readInSnapshot(Closure $read): mixed
    {
        return $this->inConsistentSnapshot(function () use ($read): mixed {
            $this->snapshotRows = $this->tableRows();

            return $read();
        });
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    protected function inConsistentSnapshot(Closure $read): mixed
    {
        if ($this->connection->transactionLevel() > 0) {
            return $read();
        }

        $this->connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->connection->statement('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');

        try {
            return $read();
        } finally {
            $this->connection->statement('ROLLBACK');
        }
    }

    /**
     * Rows in every base table of this database.
     *
     * @return array<string, int>
     */
    protected function tableRows(): array
    {
        $rows = [];

        foreach ($this->connection->select("select table_name as name from information_schema.tables where table_schema = database() and table_type = 'BASE TABLE' order by table_name") as $table) {
            $name = (string) $table->name;
            $rows[$name] = (int) $this->connection->scalar('select count(*) from `'.str_replace('`', '``', $name).'`');
        }

        return $rows;
    }

    /**
     * A dump holds exactly the tables and rows counted in the snapshot: the same tables, each
     * with a data section, and the same rows (VOLATILE_TABLES only present).
     */
    protected function ensureCovers(MySqlDumpInspection $inspection, string $what, string $hint = ''): void
    {
        $expected = $this->snapshotRows ?? [];
        $problems = $this->differences($expected, $inspection->rows, $inspection->tables);

        foreach (array_diff($inspection->tables, $inspection->dataTables) as $table) {
            $problems[] = "no data section for {$table}";
        }

        if ($problems !== []) {
            throw new RuntimeException("{$what} does not hold this database as it is now: ".implode('; ', array_slice($problems, 0, 6)).(count($problems) > 6 ? '; ...' : '').".{$hint}");
        }
    }

    /**
     * @param  array<string, int>  $expected  rows per table that must be there
     * @param  array<string, int>  $actual  rows per table found
     * @param  list<string>  $tables  tables found
     * @return list<string>
     */
    protected function differences(array $expected, array $actual, array $tables): array
    {
        $problems = [];
        $missing = array_diff(array_keys($expected), $tables);
        $extra = array_diff($tables, array_keys($expected));

        if ($missing !== []) {
            $problems[] = 'tables missing: '.implode(', ', $missing);
        }

        if ($extra !== []) {
            $problems[] = 'tables this database does not have: '.implode(', ', $extra);
        }

        foreach ($expected as $table => $count) {
            if (in_array($table, $tables, true) && ! in_array($table, self::VOLATILE_TABLES, true) && ($actual[$table] ?? 0) !== $count) {
                $problems[] = "{$table} has ".($actual[$table] ?? 0)." row(s), {$count} expected";
            }
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    public function dumpCommand(string $binary, string $optionFile, string $file): array
    {
        return [
            $binary,
            '--defaults-extra-file='.$optionFile,
            '--single-transaction',
            '--routines',
            '--triggers',
            '--hex-blob',
            '--default-character-set=utf8mb4',
            // Tablespace metadata needs the PROCESS privilege, which an application account
            // does not have; InnoDB file-per-table needs none of it.
            '--no-tablespaces',
            // Restore targets are empty, so nothing needs dropping; a dump without DROP TABLE
            // cannot destroy a table if it is ever pointed at the wrong database.
            '--skip-add-drop-table',
            ...$this->engineDumpOptions(),
            '--result-file='.$file,
            $this->database(),
        ];
    }

    /**
     * The SQL mode a restore session starts in: Laravel's strict mode, as Core's own
     * connection uses on MySQL and MariaDB. Never NO_BACKSLASH_ESCAPES, whatever the server
     * default, so the client reads strings as the dump inspection did (QA2-DB12-12).
     */
    public const RESTORE_SQL_MODE = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';

    /**
     * The restore session's first statement: utf8mb4 also on a server that ignores the
     * client's character-set handshake, and RESTORE_SQL_MODE. One SET, the form Laravel's own
     * connector uses, so it needs no multi-statement support.
     */
    public const RESTORE_INIT_COMMAND = "SET NAMES utf8mb4, SESSION sql_mode='".self::RESTORE_SQL_MODE."'";

    /**
     * @return list<string>
     */
    public function restoreCommand(string $binary, string $optionFile): array
    {
        return [
            $binary,
            '--defaults-extra-file='.$optionFile,
            // No client commands from the dump: not \u, not \!.
            ...$this->restoreSafetyOptions(),
            // The character set and SQL mode the inspection lexed the dump under.
            '--default-character-set=utf8mb4',
            '--init-command='.self::RESTORE_INIT_COMMAND,
            $this->database(),
        ];
    }

    public function serverVersion(): string
    {
        return (string) $this->connection->selectOne('select version() as v')->v;
    }

    public function manifest(string $serverVersion): array
    {
        $external = $this->adoptedClientVersion !== null;

        return [
            'driver' => $this->connection->getDriverName(),
            'engine' => $this->engine()->value,
            'server_version' => $serverVersion,
            'client' => $this->dumpBinary(),
            'client_version' => $external ? $this->adoptedClientVersion : $this->tools()['version'],
            'dump' => $external ? 'external' : 'local',
            'format' => 'sql',
            'tables' => $this->snapshotRows ?? [],
        ];
    }

    /**
     * A dump is readable when it is this engine's dump, whole (the client's header and the
     * "Dump completed" trailer it writes last, so a truncated file is refused even when its
     * checksum was recomputed), with a data section for every table, not cut by --where, and
     * without a statement a restore must never run. The entries are its CREATE TABLE
     * statements.
     */
    public function verifyArchive(string $file): int
    {
        return count($this->readable($file)->tables);
    }

    protected function readable(string $file): MySqlDumpInspection
    {
        $inspection = MySqlDumpInspection::of($file, MaintenanceWindow::TABLE);
        $label = $this->engine()->label();

        if (! $this->isDumpHeader($inspection->head)) {
            throw new RuntimeException("The database archive is not a {$label} dump (its header is not one {$this->dumpBinary()} writes).");
        }

        if (! $inspection->isComplete()) {
            throw new RuntimeException('The database archive is truncated (no "-- Dump completed" trailer).');
        }

        if ($inspection->unexpected !== null) {
            throw new RuntimeException("The database archive contains \"{$inspection->unexpected}\", which is not a line {$this->dumpBinary()} writes for a Mozia dump. A Mozia dump is of one database, never switches or creates databases, never drops anything and has no routines, triggers or views: make it with the documented options (no --databases, --all-databases, --add-drop-database or --add-drop-table; --skip-add-drop-table).");
        }

        if ($inspection->partial) {
            throw new RuntimeException('The database archive was cut with --where, so it does not hold every row.');
        }

        if ($inspection->tables === []) {
            throw new RuntimeException('The database archive creates no table.');
        }

        $empty = array_diff($inspection->tables, $inspection->dataTables);

        if ($empty !== []) {
            throw new RuntimeException('The database archive has no data for '.implode(', ', array_slice($empty, 0, 5)).(count($empty) > 5 ? ', ...' : '').' (made with --no-data?).');
        }

        return $inspection;
    }

    /**
     * The restored database holds what the backup counted: the same tables and rows
     * (VOLATILE_TABLES only present). Backups that counted nothing are not checked here.
     */
    public function verifyRestored(array $manifest): void
    {
        $expected = $manifest['database']['tables'] ?? [];

        if (! is_array($expected) || $expected === []) {
            return;
        }

        $actual = $this->tableRows();
        $problems = $this->differences(array_map('intval', $expected), $actual, array_keys($actual));

        if ($problems !== []) {
            throw new RuntimeException('The database does not hold this backup: '.implode('; ', array_slice($problems, 0, 6)).(count($problems) > 6 ? '; ...' : '').'.');
        }
    }

    public function targetTables(): array
    {
        return [
            (int) $this->connection->scalar('select count(*) from information_schema.tables where table_schema = database()'),
            'in database '.$this->database(),
        ];
    }

    /**
     * Same engine only (the caller checks), and not into an older server series: a dump can
     * use collations and syntax an older server does not have.
     */
    public function ensureRestorable(array $manifest): void
    {
        $this->tools();

        $from = $this->series((string) ($manifest['database']['server_version'] ?? ''));
        $to = $this->series($this->serverVersion());

        if ($from !== null && $to !== null && version_compare($to, $from, '<')) {
            throw new BackupToolUnavailable("The backup comes from {$this->engine()->label()} {$from}, and this server is {$to}, an older series. Restore it into {$from} or newer.");
        }
    }

    public function restore(string $file): void
    {
        $tools = $this->tools();

        $this->withOptionFile(fn (string $options): string => $this->run(
            $this->restoreCommand($tools['client'], $options),
            $this->clientBinary(),
            $file,
        ));
    }

    public function restoresAtomically(): bool
    {
        return false;
    }

    /**
     * The usable client tools, checked once: both binaries present, this engine's, and of the
     * server's series or newer.
     *
     * @return array{dump: string, client: string, version: string}
     */
    protected function tools(): array
    {
        if ($this->tools !== null) {
            return $this->tools;
        }

        $where = $this->binDir() === '' ? 'on PATH' : 'in '.$this->binDirVariable().'='.$this->binDir();
        $dump = $this->find($this->dumpBinary());
        $client = $this->find($this->clientBinary());

        if ($dump === null || $client === null) {
            throw new BackupToolUnavailable('No '.$this->dumpBinary().' and '.$this->clientBinary()." {$where}. ".$this->installAdvice());
        }

        $server = $this->series($this->serverVersion());
        $versions = [];

        // Both: a MariaDB `mysql` beside an Oracle `mysqldump` would restore into MySQL 8.4.
        foreach ([$dump, $client] as $binary) {
            try {
                $output = $this->run([$binary, '--version'], basename($binary));
            } catch (Throwable) {
                throw new BackupToolUnavailable("{$binary} does not run. ".$this->installAdvice());
            }

            $version = $this->clientVersion($output);

            if ($version === null) {
                throw new BackupToolUnavailable("{$binary} is not a {$this->engine()->label()} client: ".Str::limit(trim($output), 120).' '.$this->installAdvice());
            }

            if ($server !== null && version_compare($this->series($version) ?? '0', $server, '<')) {
                throw new BackupToolUnavailable("{$binary} is version {$version}, older than the {$this->engine()->label()} {$server} server; a client reads its own series or older. ".$this->installAdvice());
            }

            $versions[] = $version;
        }

        // The restore client must have every safety option; an unknown option is a refusal
        // here, not a silently weaker restore (QA2-DB12-14).
        try {
            $help = $this->run([$client, '--help'], basename($client));
        } catch (Throwable) {
            throw new BackupToolUnavailable("{$client} --help does not run. ".$this->installAdvice());
        }

        foreach ($this->restoreSafetyOptions() as $option) {
            $name = explode('=', $option, 2)[0];

            if (preg_match('/(?<![\w-])'.preg_quote($name, '/').'(?![\w-])/', $help) !== 1) {
                throw new BackupToolUnavailable("{$client} has no {$name} option, which a restore needs so the dump cannot run client commands. Use {$this->restoreSafetyMinimum()} or newer. ".$this->installAdvice());
            }
        }

        return $this->tools = ['dump' => $dump, 'client' => $client, 'version' => $versions[0]];
    }

    protected function find(string $tool): ?string
    {
        $dir = $this->binDir();

        if ($dir !== '') {
            $path = rtrim($dir, '/').'/'.$tool;

            return is_file($path) && is_executable($path) ? $path : null;
        }

        return (new ExecutableFinder)->find($tool);
    }

    /** major.minor of a version string, or null. */
    protected function series(string $version): ?string
    {
        return preg_match('/(\d+)\.(\d+)\.\d+/', $version, $m) === 1 ? "{$m[1]}.{$m[2]}" : null;
    }

    protected function database(): string
    {
        return (string) $this->connection->getConfig('database');
    }

    /**
     * Run $use with the path of a temporary [client] option file holding this connection's
     * credentials. It lives in a 0700 directory under storage/ and is removed afterwards, also
     * when PHP shuts down on a fatal error; a file a killed run could not remove is swept,
     * once it is an hour old, by the next run.
     *
     * @template T
     *
     * @param  Closure(string): T  $use
     * @return T
     */
    protected function withOptionFile(Closure $use): mixed
    {
        $dir = storage_path('framework/mozia-client');

        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException('Cannot create a private directory for the database client options.');
        }

        @chmod($dir, 0700);

        foreach (glob($dir.'/mozia-client-*') ?: [] as $stale) {
            if (@filemtime($stale) < time() - 3600) {
                @unlink($stale);
            }
        }

        $file = tempnam($dir, 'mozia-client-');

        if ($file === false) {
            throw new RuntimeException('Cannot create a temporary file for the database client options.');
        }

        register_shutdown_function(static function () use ($file): void {
            @unlink($file);
        });

        try {
            chmod($file, 0600);
            file_put_contents($file, $this->optionFile());

            return $use($file);
        } finally {
            @unlink($file);
        }
    }

    public function optionFile(): string
    {
        $config = $this->connection->getConfig();
        $lines = ['[client]'];

        foreach (['host' => 'host', 'port' => 'port', 'username' => 'user', 'password' => 'password', 'unix_socket' => 'socket'] as $key => $option) {
            $value = (string) ($config[$key] ?? '');

            if ($value !== '' || $option === 'password') {
                $lines[] = $option.'='.$this->optionValue($value);
            }
        }

        // The same CA the application's own connection trusts, when it has one.
        // As config/database.php names it: PHP 8.5 deprecates the PDO:: constant.
        $caOption = PHP_VERSION_ID >= 80500 ? \Pdo\Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA;
        $ca = (string) (($config['options'] ?? [])[$caOption] ?? '');

        if ($ca !== '') {
            $lines[] = 'ssl-ca='.$this->optionValue($ca);
        } else {
            array_push($lines, ...$this->withoutCaOptions());
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * A value for an option file: quoted, with backslashes escaped. A value holding both kinds
     * of quote cannot be written safely, so it is refused rather than mangled.
     */
    protected function optionValue(string $value): string
    {
        $value = str_replace('\\', '\\\\', $value);

        if (! str_contains($value, '"')) {
            return '"'.$value.'"';
        }

        if (! str_contains($value, "'")) {
            return "'".$value."'";
        }

        throw new BackupToolUnavailable('The database password contains both \' and ", which cannot be passed to the '.$this->engine()->label().' client tools safely.');
    }

    /**
     * @param  list<string>  $command
     */
    protected function run(array $command, string $tool, ?string $inputFile = null): string
    {
        $process = new Process($command, base_path(), null, null, null);

        if ($inputFile !== null) {
            $input = fopen($inputFile, 'rb');

            if ($input === false) {
                throw new RuntimeException("Cannot read {$inputFile}.");
            }

            $process->setInput($input);
        }

        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException("{$tool} failed (exit {$process->getExitCode()}): ".Str::limit(trim($process->getErrorOutput()), 400));
        }

        return $process->getOutput();
    }
}
