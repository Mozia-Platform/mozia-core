<?php

namespace App\Support\Backup\Tools;

use App\Support\Database\Dialect\Engine;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * REL-08: pg_dump / pg_restore against one connection. The commands, their arguments and
 * their environment are exactly those of Core 1.1 (formerly RunsPostgresTools).
 *
 * The database is captured from a snapshot this tool exports, and the caller's reads run in
 * that same snapshot, so the file list matches the dump exactly even online. The restore is
 * one transaction: a failure leaves the target empty.
 */
class PgDumpTool implements DatabaseDumpTool
{
    public function __construct(protected Connection $connection) {}

    public function engine(): Engine
    {
        return Engine::Postgres;
    }

    public function name(): string
    {
        return 'pg_dump';
    }

    /**
     * pg_dump reports a missing or too-old client itself, with its own message, when it runs.
     */
    public function ensureUsable(): void {}

    /**
     * pg_dump refuses a server newer than itself, so a client older than the server's major
     * would fail at the first backup.
     */
    public function describe(): string
    {
        $client = trim($this->run([$this->binary('pg_dump'), '--version'], 'pg_dump'));
        preg_match('/(\d+)/', $client, $m);
        $server = intdiv((int) $this->connection->selectOne('SHOW server_version_num')->server_version_num, 10000);

        if ((int) ($m[1] ?? 0) < $server) {
            throw new BackupToolUnavailable("{$client} is older than the PostgreSQL {$server} server, and pg_dump refuses a newer server. Install the PostgreSQL {$server} client tools and set MOZIA_PG_BIN_DIR to their directory.");
        }

        return $client;
    }

    public function supportsOnline(): bool
    {
        return true;
    }

    public function capture(string $file, Closure $read): mixed
    {
        $this->connection->beginTransaction();

        try {
            $this->connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            $snapshot = (string) $this->connection->selectOne('SELECT pg_export_snapshot() AS s')->s;

            $result = $read();

            $this->run([$this->binary('pg_dump'), '--format=custom', '--no-owner', '--no-privileges',
                "--snapshot={$snapshot}", '--file='.$file], 'pg_dump');
        } finally {
            $this->connection->rollBack();
        }

        return $result;
    }

    public function serverVersion(): string
    {
        return (string) $this->connection->selectOne('SHOW server_version')->server_version;
    }

    public function manifest(string $serverVersion): array
    {
        return [
            'driver' => 'pgsql',
            'server_version' => $serverVersion,
            'pg_dump_version' => trim($this->run([$this->binary('pg_dump'), '--version'], 'pg_dump')),
        ];
    }

    public function verifyArchive(string $file): int
    {
        return substr_count($this->run([$this->binary('pg_restore'), '--list', $file], 'pg_restore --list'), "\n");
    }

    public function targetTables(): array
    {
        return [(int) $this->connection->scalar("SELECT count(*) FROM pg_tables WHERE schemaname = 'public'"), 'in schema public'];
    }

    public function ensureRestorable(array $manifest): void {}

    public function restore(string $file): void
    {
        $this->run([$this->binary('pg_restore'), '--exit-on-error', '--single-transaction', '--no-owner', '--no-privileges',
            '--dbname='.(string) $this->connection->getConfig('database'), $file], 'pg_restore');
    }

    public function verifyRestored(array $manifest): void {}

    public function restoresAtomically(): bool
    {
        return true;
    }

    /**
     * Run a tool with connection settings in its environment -- never on its command line,
     * where a password would show in `ps`.
     *
     * @param  list<string>  $command
     */
    protected function run(array $command, string $tool): string
    {
        $process = new Process($command, base_path(), $this->environment(), null, null);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException("{$tool} failed (exit {$process->getExitCode()}): ".Str::limit(trim($process->getErrorOutput()), 400));
        }

        return $process->getOutput();
    }

    /**
     * @return array<string, string>
     */
    public function environment(): array
    {
        $config = $this->connection->getConfig();

        return [
            'PGHOST' => (string) ($config['host'] ?? ''),
            'PGPORT' => (string) ($config['port'] ?? ''),
            'PGUSER' => (string) ($config['username'] ?? ''),
            'PGPASSWORD' => (string) ($config['password'] ?? ''),
            'PGDATABASE' => (string) ($config['database'] ?? ''),
            'PGSSLMODE' => (string) ($config['sslmode'] ?? 'prefer'),
        ];
    }

    public function binary(string $tool): string
    {
        $dir = (string) config('mozia.backup.pg_bin_dir');

        return $dir === '' ? $tool : rtrim($dir, '/').'/'.$tool;
    }
}
