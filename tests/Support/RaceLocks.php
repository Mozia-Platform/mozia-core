<?php

namespace Tests\Support;

use App\Support\Database\Dialect\DialectResolver;
use App\Support\Database\Dialect\Engine;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use RuntimeException;

/**
 * Barriers and observation for the multi-process race tests, on every supported engine
 * (Core 1.2.0, DB-9).
 *
 * A barrier is a session-level application lock the test holds and a child process waits
 * on: a PostgreSQL advisory lock (by key), or GET_LOCK on MySQL and MariaDB (named
 * `mozia-race-<key>`, written into the statement so the processlist shows which key a
 * session waits on). PostgreSQL children wait in shared mode and so leave together;
 * GET_LOCK has no shared mode, so MySQL-family children take the lock and give it back at
 * once, one after another -- microseconds apart, which is all a barrier needs.
 *
 * Observation reads what each child's session is doing, by the name the child gave
 * itself (identify()):
 * - PostgreSQL: pg_stat_activity and pg_locks, as before;
 * - MySQL family: a child prints its connection id on STDERR. A wait on a barrier is
 *   information_schema.PROCESSLIST's `User lock` state. A wait on a row lock is read from
 *   InnoDB itself, exactly: information_schema.INNODB_TRX with trx_state 'LOCK WAIT' for
 *   that connection (MySQL 8.4 and MariaDB alike). Reading INNODB_TRX needs the PROCESS
 *   privilege; without it these tests fail with a message saying so, never guess.
 *   InnoDB serves INNODB_TRX from a cache that it refreshes only when nobody has read it
 *   for 100 ms, and every read restarts that interval. Polled every 25-50 ms, the cache
 *   stays as it was while polling goes on, so a lock wait that begins meanwhile is not
 *   seen and the child sits until innodb_lock_wait_timeout (F1: about 50 s). Reads are
 *   therefore spaced INNODB_TRX_SPACING_US apart.
 */
final class RaceLocks
{
    /** More than InnoDB's 100 ms cache idle time (trx0i_s CACHE_MIN_IDLE_TIME), so every read is fresh. */
    private const INNODB_TRX_SPACING_US = 150_000;

    /** When this process's last INNODB_TRX read finished (microtime). */
    private static ?float $innodbReadAt = null;

    /** Asked of the dialect, as feature code asks it: no driver-name check here. */
    public static function isPostgres(Connection $connection): bool
    {
        return app(DialectResolver::class)->for($connection)->engine() === Engine::Postgres;
    }

    /** The test takes the barrier; children that wait on it block until release(). */
    public static function hold(Connection $connection, int $key): void
    {
        self::isPostgres($connection)
            ? $connection->select('select pg_advisory_lock(?)', [$key])
            : $connection->select('select GET_LOCK('.self::name($key).', 120)');
    }

    public static function release(Connection $connection, int $key): void
    {
        self::isPostgres($connection)
            ? $connection->select('select pg_advisory_unlock(?)', [$key])
            : $connection->select('select RELEASE_LOCK('.self::name($key).')');
    }

    public static function releaseAll(Connection $connection): void
    {
        self::isPostgres($connection)
            ? $connection->select('select pg_advisory_unlock_all()')
            : $connection->select('select RELEASE_ALL_LOCKS()');
    }

    /** In a child: block until the test releases $key (0: do not wait). */
    public static function waitOn(Connection $connection, int $key): void
    {
        if ($key === 0) {
            return;
        }

        if (self::isPostgres($connection)) {
            $connection->select('select pg_advisory_lock_shared(?)', [$key]);
            $connection->select('select pg_advisory_unlock_shared(?)', [$key]);

            return;
        }

        $connection->select('select GET_LOCK('.self::name($key).', 120)');
        $connection->select('select RELEASE_LOCK('.self::name($key).')');
    }

    /** In a child: make this session findable by $name. */
    public static function identify(Connection $connection, string $name): void
    {
        if (self::isPostgres($connection)) {
            $connection->select("select set_config('application_name', ?, false)", [$name]);

            return;
        }

        fwrite(STDERR, "race-connection {$name} ".(int) $connection->scalar('select CONNECTION_ID()').PHP_EOL);
    }

    /**
     * What a child's session is doing: `key:<n>` (waiting on barrier n), `row` (waiting on
     * a row lock), `running`, or `unknown` (not connected yet).
     *
     * @param  string  $stderr  the child's error output so far (MySQL family: its connection id)
     * @param  list<int>  $keys  the barriers to recognise
     */
    public static function state(Connection $observer, string $name, string $stderr, array $keys): string
    {
        return self::isPostgres($observer)
            ? self::postgresState($observer, $name, $keys)
            : self::mySqlState($observer, $name, $stderr, $keys);
    }

    /** How many other sessions wait on barrier $key. */
    public static function waitingOn(Connection $observer, int $key): int
    {
        if (self::isPostgres($observer)) {
            return (int) $observer->scalar(
                "select count(*) from pg_locks where locktype = 'advisory' and objid = ? and not granted",
                [$key],
            );
        }

        return (int) $observer->scalar(
            "select count(*) from information_schema.PROCESSLIST where ID <> CONNECTION_ID() and STATE = 'User lock' and INFO like ?",
            ['%'.self::rawName($key).'%'],
        );
    }

    /** How many other sessions wait for a row of $table they asked FOR UPDATE. */
    public static function waitingForUpdate(Connection $observer, string $table): int
    {
        if (self::isPostgres($observer)) {
            // Inside a transaction pg_stat_activity is a snapshot taken on first read;
            // clear it on every look or the wait can never be observed.
            $observer->select('select pg_stat_clear_snapshot()');

            return (int) $observer->scalar(
                "select count(*) from pg_stat_activity where datname = current_database() and pid <> pg_backend_pid()
                   and wait_event_type = 'Lock' and query ilike ?",
                ['%from "'.$table.'"%for update%'],
            );
        }

        return (int) self::innodb($observer, fn () => $observer->scalar(
            "select count(*) from information_schema.INNODB_TRX where trx_state = 'LOCK WAIT'
               and trx_mysql_thread_id <> CONNECTION_ID() and trx_query like ?",
            ['%from `'.$table.'`%for update%'],
        ));
    }

    /** Whether the MySQL-family session $connectionId is waiting for an InnoDB row lock. */
    public static function waitsForRowLock(Connection $observer, int $connectionId): bool
    {
        return (bool) self::innodb($observer, fn () => $observer->scalar(
            "select count(*) from information_schema.INNODB_TRX where trx_state = 'LOCK WAIT' and trx_mysql_thread_id = ?",
            [$connectionId],
        ));
    }

    /**
     * Run an INNODB_TRX read, turning a missing PROCESS privilege into a clear failure.
     *
     * @template T
     *
     * @param  callable(): T  $read
     * @return T
     */
    private static function innodb(Connection $observer, callable $read): mixed
    {
        if (self::$innodbReadAt !== null) {
            $wait = (int) ceil((self::$innodbReadAt - microtime(true)) * 1_000_000) + self::INNODB_TRX_SPACING_US;

            if ($wait > 0) {
                usleep($wait);
            }
        }

        try {
            return $read();
        } catch (QueryException $e) {
            throw new RuntimeException(
                'The race tests read InnoDB lock waits from information_schema.INNODB_TRX, which needs the PROCESS '
                .'privilege. Grant it to the test user ('.(string) $observer->getConfig('username').'), e.g. '
                .'GRANT PROCESS ON *.* TO ...; this test does not fall back to guessing. '.$e->getMessage(),
                previous: $e,
            );
        } finally {
            self::$innodbReadAt = microtime(true);
        }
    }

    /** @param  list<int>  $keys */
    private static function postgresState(Connection $observer, string $name, array $keys): string
    {
        $row = $observer->selectOne(
            'select a.pid, a.wait_event_type, a.wait_event from pg_stat_activity a where a.application_name = ?',
            [$name],
        );

        if ($row === null) {
            return 'unknown';
        }

        foreach ($keys as $key) {
            if ((bool) $observer->scalar(
                "select exists (select 1 from pg_locks where pid = ? and locktype = 'advisory' and not granted and objid = ?)",
                [$row->pid, $key],
            )) {
                return "key:{$key}";
            }
        }

        return $row->wait_event_type === 'Lock' && in_array($row->wait_event, ['transactionid', 'tuple'], true)
            ? 'row'
            : 'running';
    }

    /** @param  list<int>  $keys */
    private static function mySqlState(Connection $observer, string $name, string $stderr, array $keys): string
    {
        if (preg_match('/^race-connection '.preg_quote($name, '/').' (\d+)$/m', $stderr, $match) !== 1) {
            return 'unknown';
        }

        $id = (int) $match[1];
        $row = $observer->selectOne('select STATE, INFO from information_schema.PROCESSLIST where ID = ?', [$id]);

        if ($row !== null && (string) $row->STATE === 'User lock') {
            foreach ($keys as $key) {
                if (str_contains((string) $row->INFO, self::rawName($key))) {
                    return "key:{$key}";
                }
            }
        }

        return self::waitsForRowLock($observer, $id) ? 'row' : 'running';
    }

    private static function rawName(int $key): string
    {
        return "mozia-race-{$key}";
    }

    /** The lock name as a SQL string literal (the key is an integer, so nothing to escape). */
    private static function name(int $key): string
    {
        return "'".self::rawName($key)."'";
    }
}
