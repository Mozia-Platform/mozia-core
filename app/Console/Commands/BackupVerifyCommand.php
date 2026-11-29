<?php

namespace App\Console\Commands;

use App\Support\Backup\BackupManifest;
use App\Support\Backup\Tools\DumpTools;
use App\Support\Database\Dialect\Engine;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * REL-08: check a backup without restoring it -- manifest, every artifact's checksum, and
 * that the database archive is readable (pg_restore --list on PostgreSQL; a whole dump of
 * the right engine on MySQL and MariaDB). Run it after every backup and before copying one
 * off the host. Read-only; it needs no database connection on MySQL or MariaDB.
 */
class BackupVerifyCommand extends Command
{
    protected $signature = 'mozia:backup-verify {backup : The backup directory (the one containing manifest.json)}';

    protected $description = 'Verify a mozia:backup without restoring it (read-only)';

    public function handle(DumpTools $tools): int
    {
        $directory = rtrim((string) $this->argument('backup'), '/');

        try {
            $manifest = BackupManifest::verify($directory);
            $engine = Engine::tryFrom(BackupManifest::engine($manifest));

            if ($engine === null || ! $engine->isSupported()) {
                throw new RuntimeException('The backup names an unknown database engine ('.BackupManifest::engine($manifest).').');
            }

            $entries = $tools->for($engine)->verifyArchive($directory.'/database.dump');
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
