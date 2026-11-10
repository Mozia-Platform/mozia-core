<?php

namespace App\Console\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * REL-08: run pg_dump / pg_restore / tar against the default connection.
 */
trait RunsPostgresTools
{
    /**
     * Run a tool with connection settings in its environment -- never on its command line,
     * where a password would show in `ps`.
     *
     * @param  list<string>  $command
     */
    protected function tool(array $command, string $tool): string
    {
        $config = DB::connection()->getConfig();
        $process = new Process($command, base_path(), [
            'PGHOST' => (string) ($config['host'] ?? ''),
            'PGPORT' => (string) ($config['port'] ?? ''),
            'PGUSER' => (string) ($config['username'] ?? ''),
            'PGPASSWORD' => (string) ($config['password'] ?? ''),
            'PGDATABASE' => (string) ($config['database'] ?? ''),
            'PGSSLMODE' => (string) ($config['sslmode'] ?? 'prefer'),
        ], null, null);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException("{$tool} failed (exit {$process->getExitCode()}): ".Str::limit(trim($process->getErrorOutput()), 400));
        }

        return $process->getOutput();
    }

    protected function binary(string $tool): string
    {
        $dir = (string) config('mozia.backup.pg_bin_dir');

        return $dir === '' ? $tool : rtrim($dir, '/').'/'.$tool;
    }
}
