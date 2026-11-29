<?php

namespace App\Support\Backup;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * When the current maintenance window began (Stage 2 DB-12, QA2-DB12-3).
 *
 * A dump made outside this container must be made inside the window, or it can miss writes
 * made before `php artisan down`. Laravel records no start time, with either maintenance
 * driver, so Core records one when `php artisan down` fires MaintenanceModeEnabled
 * (BackupServiceProvider) and removes it when `up` fires MaintenanceModeDisabled. For a
 * window opened before that existed, the file driver's own marker, written by `down`, is the
 * fallback. Otherwise the start is unknown, and the intake refuses rather than guess.
 */
final class MaintenanceWindow
{
    public static function marker(): string
    {
        return storage_path('framework/mozia-maintenance-started');
    }

    public static function record(): void
    {
        @file_put_contents(self::marker(), CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z'));
    }

    public static function clear(): void
    {
        @unlink(self::marker());
    }

    public static function startedAt(): ?CarbonImmutable
    {
        return self::start(
            app()->isDownForMaintenance(),
            (string) config('app.maintenance.driver', 'file'),
            self::marker(),
            storage_path('framework/down'),
        );
    }

    /**
     * @param  string  $driver  app.maintenance.driver: file or cache
     */
    public static function start(bool $down, string $driver, string $marker, string $downFile): ?CarbonImmutable
    {
        if (! $down) {
            return null;
        }

        if (is_file($marker)) {
            try {
                return CarbonImmutable::parse(trim((string) file_get_contents($marker)), 'UTC');
            } catch (Throwable) {
                return null;
            }
        }

        if ($driver === 'file' && is_file($downFile)) {
            return CarbonImmutable::createFromTimestampUTC((int) filemtime($downFile));
        }

        return null;
    }
}
