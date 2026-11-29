<?php

namespace App\Support\Backup;

use App\Support\Database\Dialect\DialectResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The maintenance windows, kept in the database (Stage 2 DB-12; QA2-DB12-3, -7, -8, -9;
 * ARCH_REVIEW_WAVE2 §18).
 *
 * A dump made outside this container must be made inside the window, or it can miss writes
 * made before `php artisan down`. Laravel records nothing about a window, so on MySQL and
 * MariaDB -- the only engines whose dumps can be made outside and adopted -- `down` inserts a
 * row into `maintenance_windows` with a fresh random token and the UTC start
 * (BackupServiceProvider), and `up` sets its ended_at. PostgreSQL's `down` writes nothing.
 *
 * The token is the proof. A --single-transaction dump reads one snapshot taken when it
 * starts, so the open window's token is in the dump's rows only if the dump began after
 * `down` committed it: exact, whatever the dump client's time zone, and on any server that
 * shares the database. The start time stays for the secondary checks on the dump's
 * completion time.
 */
final class MaintenanceWindow
{
    public const TABLE = 'maintenance_windows';

    /** How far a dump's completion time may lie ahead of this clock (clock drift only). */
    public const FUTURE_ALLOWANCE_MINUTES = 5;

    /**
     * A new window on MySQL and MariaDB: a fresh token and the start; any window left open
     * is closed first. Never raises: `down` must take the site down whatever happens here. A
     * failure is logged (class only), and `--database-dump` then refuses for want of a token.
     */
    public static function open(): void
    {
        try {
            // PostgreSQL: no database I/O at all (ARCH_REVIEW_WAVE2 §19).
            if (! self::onMySqlFamily()) {
                return;
            }

            $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');

            DB::transaction(function () use ($now): void {
                DB::table(self::TABLE)->whereNull('ended_at')->update(['ended_at' => $now]);
                DB::table(self::TABLE)->insert(['token' => bin2hex(random_bytes(32)), 'started_at' => $now]);
            });
        } catch (Throwable $e) {
            Log::warning('Could not record the maintenance window; a database dump made outside this container cannot be adopted in it ('.get_class($e).').');
        }
    }

    /** `up`: the open window ends. Never raises. PostgreSQL: no database I/O. */
    public static function close(): void
    {
        try {
            if (self::onMySqlFamily()) {
                DB::table(self::TABLE)->whereNull('ended_at')->update(['ended_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s')]);
            }
        } catch (Throwable $e) {
            Log::warning('Could not record the end of the maintenance window ('.get_class($e).').');
        }
    }

    /**
     * The open window's token and start, or null when the site is up, the engine records no
     * windows, or none is open.
     *
     * @return array{token: string, started_at: CarbonImmutable}|null
     */
    public static function current(): ?array
    {
        try {
            if (! app()->isDownForMaintenance() || ! self::onMySqlFamily()) {
                return null;
            }

            $row = DB::table(self::TABLE)->whereNull('ended_at')->orderByDesc('id')->first();
        } catch (Throwable) {
            return null;
        }

        if ($row === null || preg_match('/^[0-9a-f]{64}$/', (string) $row->token) !== 1) {
            return null;
        }

        return ['token' => (string) $row->token, 'started_at' => CarbonImmutable::parse((string) $row->started_at, 'UTC')];
    }

    /**
     * After a restore on MySQL or MariaDB (R-19-1, ARCH_REVIEW_WAVE2 §20): a window the source
     * installation had open when it was backed up is closed, so its token can never prove a
     * dump of the restored database. The rows stay, so the restored row count still matches
     * the backup. Until the operator runs `up` and then `down`, there is no open window and
     * --database-dump refuses. Nothing to do when the backup predates the table. Raises on
     * failure: the caller reports the restore as incomplete.
     */
    public static function closeRestored(): void
    {
        if (self::onMySqlFamily() && Schema::hasTable(self::TABLE)) {
            DB::table(self::TABLE)->whereNull('ended_at')->update(['ended_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s')]);
        }
    }

    /**
     * Windows are recorded on the engines whose dumps can be made outside: MySQL, MariaDB.
     * Resolving the dialect runs no query; on the `pgsql` driver nothing here touches the
     * database.
     */
    private static function onMySqlFamily(): bool
    {
        return app(DialectResolver::class)->for()->engine()->isMySqlFamily();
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
