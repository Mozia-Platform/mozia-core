<?php

namespace App\Console\Commands;

use App\Support\Backup\BackupManifest;
use App\Support\Backup\Tools\BackupToolUnavailable;
use App\Support\Backup\Tools\DatabaseDumpTool;
use App\Support\Backup\Tools\DumpTools;
use App\Support\Database\Dialect\DialectResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * REL-08: back up the database and the uploaded files together, with a manifest.
 *
 * The database is captured by the engine's dump tool (DatabaseDumpTool). On PostgreSQL that
 * is pg_dump (custom format) from a snapshot this command exports, and the `files` rows are
 * read inside that same snapshot, so the list of objects the backup must contain is exactly
 * the list in the dump -- not "roughly at the same time". On MySQL and MariaDB the dump
 * (mysqldump / mariadb-dump) takes its own snapshot, which cannot be shared, so those
 * backups always run in maintenance mode, where nothing writes in between.
 * Each local disk is then archived and every object a row references is hashed. If any is
 * missing, the backup is written but marked INCOMPLETE and exits non-zero; mozia:restore
 * refuses an incomplete backup.
 *
 * Files and database are not one atomic snapshot. Run under `php artisan down` (the
 * default requirement) so nothing writes in between. `--online` (PostgreSQL only) skips
 * that requirement; then an object deleted after the snapshot makes the backup incomplete
 * rather than wrong, and an object uploaded after it is simply extra. See
 * docs/operations/BACKUP_RESTORE.md.
 *
 * Never written: APP_KEY, .env, or any credential. The key's fingerprint is recorded.
 */
class BackupCommand extends Command
{
    protected $signature = 'mozia:backup
                            {destination : Directory to create the backup in (a new sub-directory is made)}
                            {--online : Do not require maintenance mode (PostgreSQL only)}
                            {--external-object-storage : Files live on S3-compatible storage that is backed up separately}';

    protected $description = 'Back up the database (PostgreSQL, MySQL or MariaDB) and uploaded files, with checksums and a manifest';

    public function handle(DumpTools $tools): int
    {
        $engine = app(DialectResolver::class)->for()->engine();

        if (! $engine->isSupported()) {
            return $this->refuse('mozia:backup supports PostgreSQL, MySQL and MariaDB.');
        }

        if (! $this->option('online') && ! app()->isDownForMaintenance()) {
            return $this->refuse('Run `php artisan down` first so nothing is written while the backup runs, or pass --online (see BACKUP_RESTORE.md for what that changes).');
        }

        $tool = $tools->for($engine);

        if ($this->option('online') && ! $tool->supportsOnline()) {
            return $this->refuse("--online is available on PostgreSQL only: {$tool->name()} takes its own snapshot, which the list of files cannot share, so a {$engine->label()} backup needs maintenance mode. Run `php artisan down` and back up without --online.");
        }

        $disks = $this->disks();
        $external = array_filter($disks, fn (string $disk): bool => config("filesystems.disks.{$disk}.driver") !== 'local');

        if ($external !== [] && ! $this->option('external-object-storage')) {
            return $this->refuse('Files are stored on non-local disk(s) ('.implode(', ', $external).'). A database backup without its files is incomplete: back those up with your storage provider and pass --external-object-storage to record that.');
        }

        try {
            $tool->ensureUsable();
        } catch (BackupToolUnavailable $e) {
            return $this->refuse($e->getMessage().' Nothing was written.');
        }

        $root = rtrim((string) $this->argument('destination'), '/');
        $directory = $root.'/mozia-backup-'.now()->utc()->format('Ymd\THis\Z');

        if (file_exists($directory) || ! @mkdir($directory, 0700, true)) {
            return $this->refuse("Cannot create {$directory}.");
        }

        try {
            $manifest = $this->capture($tool, $directory, array_values(array_diff($disks, $external)), $external !== []);
        } catch (Throwable $e) {
            // Whatever was written stays for inspection; without a manifest it cannot be restored.
            return $this->refuse('Backup FAILED: '.$e->getMessage()." Partial output left in {$directory}; it has no manifest and cannot be restored.");
        }

        BackupManifest::write($directory, $manifest);

        if (! $manifest['complete']) {
            return $this->refuse("Backup INCOMPLETE: {$manifest['incomplete_reason']} Written to {$directory} for inspection; it cannot be restored.");
        }

        $this->info("Backup complete: {$directory}");
        $this->line(sprintf('  database.dump %s, %d file row(s), %d object(s) archived, consistency: %s',
            $this->bytes($manifest['artifacts']['database.dump']['bytes']), $manifest['files']['rows'], $manifest['files']['objects'], $manifest['consistency']));
        $this->line('  APP_KEY is NOT in the backup. Keep the key in your secrets backup; fingerprint '.$manifest['app_key']['fingerprint'].'.');

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $localDisks
     * @return array<string, mixed>
     */
    protected function capture(DatabaseDumpTool $tool, string $directory, array $localDisks, bool $externalStorage): array
    {
        $connection = DB::connection();

        [$rows, $migrations, $serverVersion] = $tool->capture($directory.'/database.dump', fn (): array => [
            $connection->table('files')->orderBy('id')->get(['id', 'disk', 'path']),
            $connection->table('migrations')->orderBy('id')->pluck('migration')->all(),
            $tool->serverVersion(),
        ]);

        $artifacts = ['database.dump' => BackupManifest::describe($directory.'/database.dump')];

        foreach ($localDisks as $disk) {
            $archive = "files-{$disk}.tar.gz";
            $diskRoot = (string) config("filesystems.disks.{$disk}.root");
            $source = is_dir($diskRoot) ? $diskRoot : $directory.'/.empty';
            @mkdir($directory.'/.empty');
            $this->tar(['tar', '-czf', $directory.'/'.$archive, '-C', $source, '.']);
            @rmdir($directory.'/.empty');
            $artifacts[$archive] = BackupManifest::describe($directory.'/'.$archive);
        }

        // Every object a row in the snapshot references, hashed from its disk.
        $lines = [];
        $missing = 0;
        $bytes = 0;

        foreach ($rows as $row) {
            $disk = $row->disk ?: 'local';

            if (! in_array($disk, $localDisks, true)) {
                continue;
            }

            $file = rtrim((string) config("filesystems.disks.{$disk}.root"), '/').'/'.$row->path;

            if (! is_file($file)) {
                $missing++;

                continue;
            }

            $bytes += (int) filesize($file);
            $lines[] = hash_file('sha256', $file)."\t{$disk}\t{$row->path}";
        }

        file_put_contents($directory.'/files.sha256', $lines === [] ? '' : implode("\n", $lines)."\n");
        $artifacts['files.sha256'] = BackupManifest::describe($directory.'/files.sha256');

        return [
            'format' => BackupManifest::FORMAT,
            'complete' => $missing === 0,
            'incomplete_reason' => $missing === 0 ? null : "{$missing} file row(s) reference an object that is not on disk.",
            'created_at' => now()->utc()->toIso8601String(),
            'consistency' => app()->isDownForMaintenance() ? 'maintenance-mode' : 'online-snapshot',
            'code' => [
                'commit' => $this->commit(),
                'composer_lock_sha256' => is_file(base_path('composer.lock')) ? hash_file('sha256', base_path('composer.lock')) : null,
            ],
            'php_version' => PHP_VERSION,
            'database' => $tool->manifest($serverVersion),
            'migrations' => $migrations,
            'app_key' => [
                'fingerprint' => BackupManifest::currentFingerprint(),
                'cipher' => config('app.cipher'),
                'previous_keys' => count(array_filter((array) config('app.previous_keys'))),
            ],
            'files' => [
                'rows' => $rows->count(),
                'objects' => count($lines),
                'missing' => $missing,
                'bytes' => $bytes,
                'disks' => $localDisks,
                'object_storage' => $externalStorage ? 'external' : 'included',
            ],
            'artifacts' => $artifacts,
        ];
    }

    /**
     * @return list<string>
     */
    protected function disks(): array
    {
        $used = DB::table('files')->distinct()->pluck('disk')->map(fn ($disk): string => $disk ?: 'local')->all();

        return array_values(array_unique(array_merge(['local', 'public'], $used)));
    }

    /**
     * @param  list<string>  $command
     */
    protected function tar(array $command): void
    {
        $process = new Process($command, base_path(), null, null, null);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException("tar failed (exit {$process->getExitCode()}): ".Str::limit(trim($process->getErrorOutput()), 400));
        }
    }

    protected function commit(): ?string
    {
        $head = base_path('.git/HEAD');

        if (! is_file($head)) {
            return null;
        }

        $process = new Process(['git', 'rev-parse', 'HEAD'], base_path());
        $process->run();

        return $process->isSuccessful() ? trim($process->getOutput()) : null;
    }

    protected function bytes(int $bytes): string
    {
        return $bytes >= 1048576 ? round($bytes / 1048576, 1).' MiB' : round($bytes / 1024, 1).' KiB';
    }

    protected function refuse(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
