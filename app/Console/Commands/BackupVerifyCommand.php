<?php

namespace App\Console\Commands;

use App\Console\Concerns\RunsPostgresTools;
use App\Support\Backup\BackupManifest;
use Illuminate\Console\Command;
use Throwable;

/**
 * REL-08: check a backup without restoring it -- manifest, every artifact's checksum, and
 * that pg_restore can read the database archive. Run it after every backup and before
 * copying one off the host. Read-only.
 */
class BackupVerifyCommand extends Command
{
    use RunsPostgresTools;

    protected $signature = 'mozia:backup-verify {backup : The backup directory (the one containing manifest.json)}';

    protected $description = 'Verify a mozia:backup without restoring it (read-only)';

    public function handle(): int
    {
        $directory = rtrim((string) $this->argument('backup'), '/');

        try {
            $manifest = BackupManifest::verify($directory);
            $entries = substr_count($this->tool([$this->binary('pg_restore'), '--list', $directory.'/database.dump'], 'pg_restore --list'), "\n");
        } catch (Throwable $e) {
            $this->error('Backup verification FAILED: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('Backup verified: every artifact matches its checksum and the database archive is readable.');
        $this->line(sprintf('  created %s (%s), %d archive entries, %d file row(s), %d object(s), APP_KEY %s, object storage %s.',
            $manifest['created_at'], $manifest['consistency'], $entries, $manifest['files']['rows'], $manifest['files']['objects'],
            $manifest['app_key']['fingerprint'], $manifest['files']['object_storage']));

        $current = BackupManifest::currentFingerprint();
        if ($current !== null && $current !== $manifest['app_key']['fingerprint']) {
            $this->warn('  This environment\'s APP_KEY is NOT the backup\'s key; a restore here would be refused.');
        }

        return self::SUCCESS;
    }
}
