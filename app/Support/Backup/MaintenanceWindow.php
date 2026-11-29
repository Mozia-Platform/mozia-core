<?php

namespace App\Support\Backup;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The current maintenance window, kept in the database (Stage 2 DB-12; QA2-DB12-3, -7, -8, -9).
 *
 * A dump made outside this container must be made inside the window, or it can miss writes
 * made before `php artisan down`. Laravel records nothing about a window, so when `down` fires
 * MaintenanceModeEnabled, Core writes a fresh random token and the UTC start into the one row
 * of `maintenance_windows` (BackupServiceProvider); `up` deletes it.
 *
 * The token is the proof. A --single-transaction dump reads one snapshot taken when it
 * starts, so the token is in the dump's data only if the dump began after `down` committed
 * it: exact, whatever the dump client's time zone, and on any server that shares the
 * database. The start time stays for the secondary checks on the dump's completion time.
 */
final class MaintenanceWindow
{
    public const TABLE = 'maintenance_windows';

    /** How far a dump's completion time may lie ahead of this clock (clock drift only). */
    public const FUTURE_ALLOWANCE_MINUTES = 5;

    /**
     * A new window: a fresh token and the start. A failure is logged, not raised: `down` must
     * still take the site down; a dump made outside is then refused for want of a token.
     */
    public static function open(): void
    {
        try {
            DB::table(self::TABLE)->updateOrInsert(['id' => 1], [
                'token' => bin2hex(random_bytes(32)),
                'started_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s'),
            ]);
        } catch (Throwable $e) {
            Log::warning('Could not record the maintenance window; a database dump made outside this container cannot be adopted in it ('.get_class($e).').');
        }
    }

    public static function close(): void
    {
        try {
            DB::table(self::TABLE)->delete();
        } catch (Throwable $e) {
            Log::warning('Could not clear the maintenance window record ('.get_class($e).').');
        }
    }

    /**
     * The open window's token and start, or null when the site is up or no window was recorded.
     *
     * @return array{token: string, started_at: CarbonImmutable}|null
     */
    public static function current(): ?array
    {
        if (! app()->isDownForMaintenance()) {
            return null;
        }

        try {
            $row = DB::table(self::TABLE)->where('id', 1)->first();
        } catch (Throwable) {
            return null;
        }

        if ($row === null || preg_match('/^[0-9a-f]{64}$/', (string) $row->token) !== 1) {
            return null;
        }

        return ['token' => (string) $row->token, 'started_at' => CarbonImmutable::parse((string) $row->started_at, 'UTC')];
    }

    /**
     * Why a dump that completed at $completed cannot come from the window that began at
     * $start, or null when it can. Secondary to the token.
     *
     * The time comes from the dump's "-- Dump completed on" line: the client's local time
     * without a zone, read as UTC. A completion more than FUTURE_ALLOWANCE_MINUTES after $now
     * is refused (A-17-1): it means a client ahead of UTC.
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
}
