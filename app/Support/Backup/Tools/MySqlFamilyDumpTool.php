<?php

namespace App\Support\Backup\Tools;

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
 * Credentials reach the client in a temporary option file (mode 0600, removed afterwards),
 * never on the command line, where `ps` would show them.
 *
 * Where no compatible client can run here -- MySQL 8.4 in the official image, which is
 * musl-based while Oracle's client needs glibc (owner decision on Q7) -- the dump is made
 * outside, by the official client on a host or in a sidecar, and adopt() takes it in: it is
 * checked to be a whole dump of this database by a client of the server's series, made
 * after maintenance mode began (the command checks that), and recorded like any other.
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

        return $result;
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
        $this->verifyArchive($source);
        $head = $this->head($source);
        $label = $this->engine()->label();

        $database = preg_match('/^-- Host: .*\bDatabase: (\S+)/m', $head, $m) === 1 ? $m[1] : null;

        if ($database !== $this->database()) {
            throw new RuntimeException('The dump is of database '.($database ?? '(not named in its header)').", not {$this->database()}.");
        }

        $server = $this->series($this->serverVersion());
        $dumped = preg_match('/^-- Server version\s+(\S+)/m', $head, $m) === 1 ? $this->series($m[1]) : null;

        if ($dumped !== $server) {
            throw new RuntimeException("The dump comes from a {$label} ".($dumped ?? 'unknown')." server; this one is {$server}. Dump this server.");
        }

        $client = $this->headerClientVersion($head);

        if ($client === null || version_compare($this->series($client) ?? '0', (string) $server, '<')) {
            throw new RuntimeException('The dump was made by '.($client === null ? 'an unknown client' : "client {$client}").", not a {$label} client of the {$server} series or newer. ".$this->installAdvice());
        }

        $result = $this->readInSnapshot($read);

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

    /** The first lines of a dump, where its client writes the header. */
    protected function head(string $file, int $lines = 8): string
    {
        $handle = @fopen($file, 'rb');

        if ($handle === false) {
            throw new RuntimeException("Cannot read {$file}.");
        }

        try {
            $head = '';
            for ($i = 0; $i < $lines && ($line = fgets($handle)) !== false; $i++) {
                $head .= $line;
            }

            return $head;
        } finally {
            fclose($handle);
        }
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
            ...$this->engineDumpOptions(),
            '--result-file='.$file,
            $this->database(),
        ];
    }

    /**
     * @return list<string>
     */
    public function restoreCommand(string $binary, string $optionFile): array
    {
        return [$binary, '--defaults-extra-file='.$optionFile, '--default-character-set=utf8mb4', $this->database()];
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
        ];
    }

    /**
     * A dump is readable when it is this engine's dump and it is whole: it starts with the
     * client's header and ends with the "Dump completed" trailer the client writes last, so a
     * truncated file is refused even when its checksum was recomputed. The entries are its
     * CREATE TABLE statements.
     */
    public function verifyArchive(string $file): int
    {
        $handle = @fopen($file, 'rb');

        if ($handle === false) {
            throw new RuntimeException("Cannot read {$file}.");
        }

        try {
            $head = $this->head($file, 3);

            if (! $this->isDumpHeader($head)) {
                throw new RuntimeException('The database archive is not a '.$this->engine()->label().' dump (its header is not one '.$this->dumpBinary().' writes). Nothing was restored.');
            }

            rewind($handle);
            $tables = 0;
            $last = '';

            while (($line = fgets($handle)) !== false) {
                if (str_starts_with($line, 'CREATE TABLE ')) {
                    $tables++;
                }

                if (trim($line) !== '') {
                    $last = $line;
                }
            }
        } finally {
            fclose($handle);
        }

        if (! str_starts_with($last, '-- Dump completed')) {
            throw new RuntimeException('The database archive is truncated (no "-- Dump completed" trailer). Nothing was restored.');
        }

        return $tables;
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

        try {
            $output = $this->run([$dump, '--version'], $this->dumpBinary());
        } catch (Throwable $e) {
            throw new BackupToolUnavailable($dump.' does not run ('.$e->getMessage().'). '.$this->installAdvice());
        }

        $version = $this->clientVersion($output);

        if ($version === null) {
            throw new BackupToolUnavailable("{$dump} is not a {$this->engine()->label()} client: ".Str::limit(trim($output), 120).' '.$this->installAdvice());
        }

        $server = $this->series($this->serverVersion());

        if ($server !== null && version_compare($this->series($version) ?? '0', $server, '<')) {
            throw new BackupToolUnavailable("{$dump} is version {$version}, older than the {$this->engine()->label()} {$server} server; a dump client reads its own series or older. ".$this->installAdvice());
        }

        return $this->tools = ['dump' => $dump, 'client' => $client, 'version' => $version];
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
     * credentials, and remove the file afterwards.
     *
     * @template T
     *
     * @param  Closure(string): T  $use
     * @return T
     */
    protected function withOptionFile(Closure $use): mixed
    {
        $file = tempnam(sys_get_temp_dir(), 'mozia-client-');

        if ($file === false) {
            throw new RuntimeException('Cannot create a temporary file for the database client options.');
        }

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
