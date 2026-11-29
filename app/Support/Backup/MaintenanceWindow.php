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

    /** How far a dump's completion time may lie ahead of this clock (clock drift only). */
    public const FUTURE_ALLOWANCE_MINUTES = 5;

    /**
     * Why a dump that completed at $completed cannot come from the window that began at
     * $start, or null when it can.
     *
     * The time comes from the dump's "-- Dump completed on" line: the client's local time
     * without a zone, read as UTC. A client ahead of UTC would make a dump from before the
     * window look as if it were inside it, and such a time also lies in the future, so a
     * completion more than FUTURE_ALLOWANCE_MINUTES after $now is refused (A-17-1). A client
     * behind UTC only ever looks earlier, which the window check already refuses.
     */
    public static function completionProblem(?CarbonImmutable $completed, CarbonImmutable $start, CarbonImmutable $now): ?string
    {
        $utc = static fn (CarbonImmutable $t): string => $t->utc()->format('Y-m-d H:i:s').' UTC';

        return match (true) {
            $completed === null => 'it has no completion time',
            $completed->gt($now->addMinutes(self::FUTURE_ALLOWANCE_MINUTES)) => 'it completed at '.$utc($completed).', later than now ('.$utc($now).'), so its client clock is not on UTC: run the dump client with TZ=UTC, as the official image does, and make the dump again',
            $completed->lt($start) => 'it completed at '.$utc($completed).', before this maintenance window began at '.$utc($start).', so writes made before `php artisan down` may be missing from it: make the dump after `php artisan down`, with the client in UTC',
            default => null,
        };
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
