<?php

namespace App\Console\Commands;

use App\Support\Backup\BackupManifest;
use App\Support\Backup\Tools\DumpTools;
use App\Support\Database\Dialect\DialectResolver;
use App\Support\Database\Dialect\Engine;
use App\Support\Security\EncryptedDataProbe;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * REL-08: restore a mozia:backup into an EMPTY environment, or refuse before touching it.
 *
 * Run it in the target installation: its .env names the target database and its storage
 * directory. Every refusal is decided before anything is written:
 *
 *   - the backup is complete and every artifact matches its checksum;
 *   - the target database is the engine the backup came from (no cross-engine restore);
 *   - this APP_KEY is the one the data was encrypted with (by fingerprint);
 *   - this code knows every migration the backup's schema has;
 *   - the target database has no tables and the target disks hold no files.
 *
 * Then the files are unpacked into staging directories and checked object by object, the
 * database is restored (on PostgreSQL in ONE transaction, `pg_restore --single-transaction
 * --exit-on-error`, so a failure leaves it empty; on MySQL and MariaDB the dump's DDL
 * commits as it goes, and a failure says so), the staged files are moved into place, and
 * the result is verified: every file row has its object with the recorded checksum, and
 * the encrypted data decrypts. It never drops, truncates or overwrites anything; a failure
 * after the database step says exactly what is where.
 */
class RestoreCommand extends Command
{
    protected $signature = 'mozia:restore
                            {backup : The backup directory (the one containing manifest.json)}
                            {--yes : Do not ask for confirmation}';

    protected $description = 'Restore a mozia:backup into an empty database and empty storage, verifying it end to end';

    public function handle(EncryptedDataProbe $probe, DumpTools $tools): int
    {
        $directory = rtrim((string) $this->argument('backup'), '/');

        // --- preflight: nothing is written before all of this passes -------------------
        try {
            $manifest = BackupManifest::verify($directory);
            $source = Engine::tryFrom(BackupManifest::engine($manifest));

            if ($source === null || ! $source->isSupported()) {
                throw new RuntimeException('The backup names an unknown database engine ('.BackupManifest::engine($manifest).'). Nothing was restored.');
            }

            $tool = $tools->for($source);
            $tool->verifyArchive($directory.'/database.dump');
        } catch (Throwable $e) {
            return $this->refuse($e->getMessage());
        }

        if (app(DialectResolver::class)->for()->engine() !== $source) {
            return $this->refuse("The target database must be {$source->label()}: a backup restores only into the engine it was taken from. Nothing was restored.");
        }

        $expected = $manifest['app_key']['fingerprint'] ?? null;
        $actual = BackupManifest::currentFingerprint();

        if ($actual === null) {
            return $this->refuse('APP_KEY is not set in this environment. Set the ORIGINAL key of the backed-up installation (from your secrets backup) and run again. Nothing was restored.');
        }

        if ($expected !== $actual) {
            return $this->refuse("APP_KEY does not match the backup (backup {$expected}, this environment {$actual}). With another key, encrypted plugin secrets and two-factor secrets are unreadable. Set the original key from your secrets backup. Nothing was restored.");
        }

        if (($unknown = BackupManifest::unknownMigrations($manifest['migrations'] ?? [])) !== []) {
            return $this->refuse('The backup was taken from a newer schema than this code knows ('.count($unknown).' unknown migration(s), e.g. '.$unknown[0].'). Restore it with the Mozia version it came from. Nothing was restored.');
        }

        [$tables, $where] = $tool->targetTables();

        if ($tables > 0) {
            return $this->refuse("The target database is not empty ({$tables} table(s) {$where}). mozia:restore never restores over existing data: create an empty database for it. Nothing was restored.");
        }

        try {
            $tool->ensureRestorable($manifest);
        } catch (Throwable $e) {
            return $this->refuse($e->getMessage().' Nothing was restored.');
        }

        $disks = $manifest['files']['disks'] ?? [];

        foreach ($disks as $disk) {
            $root = $this->diskRoot($disk);

            if ($this->holdsFiles($root)) {
                return $this->refuse("The target '{$disk}' disk ({$root}) already contains files. Restore into empty storage. Nothing was restored.");
            }
        }

        if (($manifest['files']['object_storage'] ?? 'included') === 'external') {
            $this->warn('This backup does not contain the objects on external (S3-compatible) storage; restore those with your storage provider.');
        }

        $this->line("Backup: {$manifest['created_at']} ({$manifest['consistency']}), {$manifest['files']['objects']} object(s), schema of ".count($manifest['migrations']).' migration(s).');

        if (! $this->option('yes') && ! $this->confirm('Restore it into this (empty) environment?')) {
            return $this->refuse('Not confirmed. Nothing was restored.');
        }

        // --- stage and check the files -------------------------------------------------
        $staging = [];

        try {
            foreach ($disks as $disk) {
                $staging[$disk] = $this->diskRoot($disk).'.mozia-restore-staging';
                File::ensureDirectoryExists($staging[$disk], 0700);
                $this->tar(['tar', '-xzf', $directory."/files-{$disk}.tar.gz", '-C', $staging[$disk]]);
            }

            $this->checkObjects($directory.'/files.sha256', fn (string $disk): string => $staging[$disk] ?? '');
        } catch (Throwable $e) {
            $this->discardStaging($staging);

            return $this->refuse('File restore check FAILED: '.$e->getMessage().' The database was not touched.');
        }

        // --- the database (one transaction on PostgreSQL) -------------------------------
        try {
            $tool->restore($directory.'/database.dump');
        } catch (Throwable $e) {
            $this->discardStaging($staging);

            return $this->refuse($tool->restoresAtomically()
                ? 'Database restore FAILED and was rolled back; the target database is still empty. '.$e->getMessage()
                : 'Database restore FAILED. '.$source->label().' commits the DDL in a dump as it goes, so the target database may now hold part of the backup: drop and recreate it, empty, before running mozia:restore again. Uploaded files were not touched. '.$e->getMessage());
        }

        // --- files into place ----------------------------------------------------------
        foreach ($staging as $disk => $path) {
            $root = $this->diskRoot($disk);

            if (! $this->moveInto($path, $root)) {
                return $this->refuse("RESTORE INCOMPLETE: the database is restored, but the '{$disk}' files could not be moved into {$root}. They are verified and staged in {$path}; move them there yourself, then run `php artisan mozia:deployment-check`.");
            }
        }

        // --- verify the result ---------------------------------------------------------
        try {
            $this->checkObjects($directory.'/files.sha256', fn (string $disk): string => $this->diskRoot($disk));
            $restoredRows = DB::table('files')->count();

            if ($restoredRows !== $manifest['files']['rows']) {
                throw new RuntimeException("{$restoredRows} file row(s) restored, the backup recorded {$manifest['files']['rows']}.");
            }
        } catch (Throwable $e) {
            return $this->refuse('RESTORE INCOMPLETE: '.$e->getMessage());
        }

        $encryption = $probe->probe();

        if ($encryption['failed'] > 0) {
            return $this->refuse("RESTORE INCOMPLETE: {$encryption['failed']} of {$encryption['checked']} encrypted value(s) cannot be decrypted with this APP_KEY.");
        }

        file_put_contents(storage_path('mozia-restore.json'), json_encode([
            'restored_at' => now()->utc()->toIso8601String(),
            'backup_created_at' => $manifest['created_at'],
            'backup_sha256' => $manifest['artifacts']['database.dump']['sha256'],
        ], JSON_PRETTY_PRINT)."\n");

        $pending = count(BackupManifest::pendingMigrations($manifest['migrations']));

        $this->info('Restore complete and verified.');
        $this->line(sprintf('  %d file row(s), %d object(s) checked, %d encrypted value(s) decrypted.', $restoredRows, $manifest['files']['objects'], $encryption['checked']));
        $this->line($pending > 0
            ? "  This code has {$pending} migration(s) newer than the backup: run `php artisan migrate`, then `php artisan mozia:deployment-check`."
            : '  Next: `php artisan mozia:deployment-check`, then `php artisan up` if the source was left in maintenance mode.');

        return self::SUCCESS;
    }

    /**
     * A fresh installation's storage directories hold only the repository's .gitignore
     * placeholders; those do not count as data.
     */
    protected function holdsFiles(string $root): bool
    {
        if (! is_dir($root)) {
            return false;
        }

        foreach (File::allFiles($root, true) as $file) {
            if ($file->getFilename() !== '.gitignore') {
                return true;
            }
        }

        return false;
    }

    /**
     * Move every staged entry into the (empty) disk root; only a .gitignore placeholder may
     * be replaced.
     */
    protected function moveInto(string $staging, string $root): bool
    {
        File::ensureDirectoryExists($root, 0755);

        foreach (array_diff((array) scandir($staging), ['.', '..']) as $entry) {
            $target = $root.'/'.$entry;

            if (file_exists($target) && ! ($entry === '.gitignore' && is_file($target) && @unlink($target))) {
                return false;
            }

            if (! @rename($staging.'/'.$entry, $target)) {
                return false;
            }
        }

        return @rmdir($staging);
    }

    protected function diskRoot(string $disk): string
    {
        return rtrim((string) config("filesystems.disks.{$disk}.root"), '/');
    }

    /**
     * Every object the backup recorded is present under `$root(disk)` with its checksum.
     *
     * @param  callable(string): string  $root
     */
    protected function checkObjects(string $list, callable $root): void
    {
        $missing = 0;
        $mismatched = 0;

        foreach (file($list, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            [$sha, $disk, $path] = explode("\t", $line, 3);
            $file = $root($disk).'/'.$path;

            if (! is_file($file)) {
                $missing++;
            } elseif (hash_file('sha256', $file) !== $sha) {
                $mismatched++;
            }
        }

        if ($missing + $mismatched > 0) {
            throw new RuntimeException("{$missing} recorded object(s) missing and {$mismatched} with a different checksum.");
        }
    }

    /**
     * Only our own staging copies are removed -- never anything that was there before.
     *
     * @param  array<string, string>  $staging
     */
    protected function discardStaging(array $staging): void
    {
        foreach ($staging as $path) {
            if (str_ends_with($path, '.mozia-restore-staging')) {
                File::deleteDirectory($path);
            }
        }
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

    protected function refuse(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
