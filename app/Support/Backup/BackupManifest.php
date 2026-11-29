<?php

namespace App\Support\Backup;

use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * REL-08: what a Mozia backup is, and how one is checked before anything is restored.
 *
 * A backup is a directory:
 *
 *   manifest.json     what was captured, from what, when, and the sha256 of every artifact
 *   database.dump     the engine's dump: pg_dump custom format, taken from one exported
 *                     snapshot; or mysqldump / mariadb-dump SQL (`database.engine`)
 *   files-<disk>.tar.gz   each local disk's root, one archive per disk
 *   files.sha256      sha256 of every object a `files` row references, as of that snapshot
 *   SHA256SUMS        the same artifact checksums, in `shasum -c` form for operators
 *
 * It never contains APP_KEY, .env or any credential. It records the key's FINGERPRINT,
 * which can say "this is not the key the data was encrypted with" but can never stand in
 * for the key: without the original key, encrypted plugin secrets and two-factor secrets
 * cannot be read. The key is backed up separately, in a secrets store (INSTALL.md).
 */
class BackupManifest
{
    public const FORMAT = 'mozia-backup/1';

    public const FILE = 'manifest.json';

    /**
     * A one-way, domain-separated fingerprint of the application key. Safe to print and
     * store: the key is 32 random bytes, so the hash reveals nothing usable.
     */
    public static function fingerprint(string $appKey): string
    {
        $raw = str_starts_with($appKey, 'base64:') ? (string) base64_decode(substr($appKey, 7), true) : $appKey;

        return 'sha256:'.substr(hash_hmac('sha256', 'mozia-app-key-fingerprint/v1', $raw), 0, 24);
    }

    /**
     * The engine a backup came from: `database.engine` (MySQL family, Core 1.2.0), else its
     * driver. Backups made before 1.2.0 are PostgreSQL.
     *
     * @param  array<string, mixed>  $manifest
     */
    public static function engine(array $manifest): string
    {
        return (string) ($manifest['database']['engine'] ?? $manifest['database']['driver'] ?? 'pgsql');
    }

    public static function currentFingerprint(): ?string
    {
        $key = (string) config('app.key');

        return $key === '' ? null : self::fingerprint($key);
    }

    /**
     * Read and check a backup directory. Throws with an operator-facing message on the
     * first problem; returns the manifest when every artifact is present and intact.
     *
     * @return array<string, mixed>
     */
    public static function verify(string $directory): array
    {
        if (! is_dir($directory)) {
            throw new RuntimeException("Backup directory not found: {$directory}");
        }

        $path = $directory.'/'.self::FILE;

        if (! is_file($path)) {
            throw new RuntimeException('Not a Mozia backup: manifest.json is missing. Nothing was restored.');
        }

        $manifest = json_decode((string) file_get_contents($path), true);

        if (! is_array($manifest) || ($manifest['format'] ?? null) !== self::FORMAT) {
            throw new RuntimeException('Unreadable or unsupported manifest.json (expected format '.self::FORMAT.'). Nothing was restored.');
        }

        if (($manifest['complete'] ?? false) !== true) {
            throw new RuntimeException('The backup is marked incomplete: '.($manifest['incomplete_reason'] ?? 'no reason recorded').' It cannot be restored.');
        }

        foreach ($manifest['artifacts'] ?? [] as $name => $artifact) {
            $file = $directory.'/'.$name;

            if (! is_file($file)) {
                throw new RuntimeException("Artifact {$name} is missing from the backup. Nothing was restored.");
            }

            if (filesize($file) !== $artifact['bytes'] || hash_file('sha256', $file) !== $artifact['sha256']) {
                throw new RuntimeException("Artifact {$name} does not match its checksum: the backup is corrupted. Nothing was restored.");
            }
        }

        foreach (['database.dump', 'files.sha256'] as $required) {
            if (! isset($manifest['artifacts'][$required])) {
                throw new RuntimeException("The manifest does not list {$required}: the backup is partial. Nothing was restored.");
            }
        }

        return $manifest;
    }

    /**
     * Migrations the backup's schema has that this code does not know: restoring them would
     * give the code a schema it was not written for. The reverse (code ahead of the backup)
     * is fine -- `php artisan migrate` after the restore brings the schema forward.
     *
     * @param  list<string>  $backupMigrations
     * @return list<string>
     */
    public static function unknownMigrations(array $backupMigrations): array
    {
        return array_values(array_diff($backupMigrations, self::codeMigrations()));
    }

    /**
     * Migrations this code has that the backup's schema does not: `migrate` applies them.
     *
     * @param  list<string>  $backupMigrations
     * @return list<string>
     */
    public static function pendingMigrations(array $backupMigrations): array
    {
        return array_values(array_diff(self::codeMigrations(), $backupMigrations));
    }

    /**
     * @return list<string>
     */
    public static function codeMigrations(): array
    {
        return collect(File::glob(database_path('migrations/*.php')))
            ->merge(File::glob(base_path('Modules/*/database/migrations/*.php')))
            ->map(fn (string $file): string => basename($file, '.php'))
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    public static function write(string $directory, array $manifest): void
    {
        $sums = [];

        foreach ($manifest['artifacts'] as $name => $artifact) {
            $sums[] = "{$artifact['sha256']}  {$name}";
        }

        file_put_contents($directory.'/'.self::FILE, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        file_put_contents($directory.'/SHA256SUMS', implode("\n", $sums)."\n");
    }

    /**
     * @return array{bytes: int, sha256: string}
     */
    public static function describe(string $file): array
    {
        return ['bytes' => (int) filesize($file), 'sha256' => (string) hash_file('sha256', $file)];
    }
}
