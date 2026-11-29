<?php

namespace Tests\Compatibility;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Assert;
use Throwable;

/**
 * The servers an engine-probe run talks to, as named connections (DB-15).
 *
 * A probe never uses the default connection. Each engine it covers is reached through
 * `probe_<engine>`, configured here from the environment, so one job can hold all four
 * servers on distinct ports and a developer can point a single probe at a single server:
 *
 *   PROBE_PGSQL_PORT, PROBE_MYSQL_PORT, PROBE_MARIADB1011_PORT, PROBE_MARIADB114_PORT
 *   PROBE_HOST (127.0.0.1), PROBE_DATABASE (testing), PROBE_USERNAME, PROBE_PASSWORD
 *   PROBE_ROOT_PASSWORD (MySQL family only; the probes that need an administrator)
 *
 * An engine whose port is not set is not part of the run, and its probes skip. An engine
 * whose port IS set must answer and must be the server it claims to be: a probe that ran
 * against MariaDB 10.11 while reporting MariaDB 11.4 would be worse than no probe.
 *
 * The MySQL-family connections carry the Core 1.2.0 connection contract (contract 4.7):
 * binary NO PAD collation, READ COMMITTED, UTC session, strict mode, InnoDB. Probes that
 * pin behaviour outside that contract (PRB-08 under REPEATABLE READ) override it per
 * connection role.
 */
final class ProbeTargets
{
    public const ALL = ['pgsql', 'mysql', 'mariadb1011', 'mariadb114'];

    public const MYSQL_FAMILY = ['mysql', 'mariadb1011', 'mariadb114'];

    /**
     * The D4 byte-order fixture. PRB-11 sorts it with the MySQL-family binary casts, PRB-24
     * with pg COLLATE "C"; both must equal its PHP byte order (sort SORT_STRING), so the
     * engines agree with each other. Includes 'B' < 'a' < 'é' < '日' and a trailing space.
     */
    public const BYTE_ORDER_FIXTURE = ['b', 'B', 'a', 'A', 'a ', ' a', 'aa', 'é', 'É', 'e', 'ä', '日', 'Z', 'z', '_', '0', '😀', ''];

    /** Server version prefix each engine key must report. */
    private const SERIES = [
        'pgsql' => '16.',
        'mysql' => '8.4.',
        'mariadb1011' => '10.11.',
        'mariadb114' => '11.4.',
    ];

    /** @var array<string, true> connection names opened by the current test */
    private static array $opened = [];

    /** @var array<string, list<string>> tables created by the current test, per owning connection */
    private static array $tables = [];

    /** @var array<string, string> engine => verified server version */
    private static array $verified = [];

    /**
     * The named connection for $engine. $role distinguishes concurrent sessions on the
     * same server ('a' is the probe's own; 'b', 'rr', ... are extra sessions).
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function connect(string $engine, string $role = 'a', array $overrides = []): Connection
    {
        $port = self::env(strtoupper($engine).'_PORT');

        if ($port === null) {
            Assert::markTestSkipped("{$engine} is not part of this run (PROBE_".strtoupper($engine).'_PORT is not set).');
        }

        $name = 'probe_'.$engine.($role === 'a' ? '' : '_'.$role);

        config(["database.connections.{$name}" => array_merge(self::config($engine, $port), $overrides)]);
        DB::purge($name);
        self::$opened[$name] = true;

        $connection = DB::connection($name);
        self::verify($engine, $connection);

        return $connection;
    }

    public static function isPg(string $engine): bool
    {
        return $engine === 'pgsql';
    }

    public static function isMySql(string $engine): bool
    {
        return $engine === 'mysql';
    }

    public static function isMariaDb(string $engine): bool
    {
        return str_starts_with($engine, 'mariadb');
    }

    /** The binary NO PAD collation of contract 4.7 / 4.9. */
    public static function binCollation(string $engine): string
    {
        return self::isMySql($engine) ? 'utf8mb4_0900_bin' : 'utf8mb4_nopad_bin';
    }

    /** The accent-sensitive, case-insensitive collation of search option M1 (contract 4.4). */
    public static function asCiCollation(string $engine): string
    {
        return self::isMySql($engine) ? 'utf8mb4_0900_as_ci' : 'utf8mb4_uca1400_as_ci';
    }

    /** Column type for a JSON document. */
    public static function jsonType(string $engine): string
    {
        return self::isPg($engine) ? 'jsonb' : 'JSON';
    }

    public static function rootPassword(): ?string
    {
        return self::env('ROOT_PASSWORD');
    }

    /**
     * Create a probe-owned table, dropping a leftover of the same name first. Every name
     * starts with probe_; cleanup() drops them after the test, on success or failure.
     */
    public static function table(Connection $connection, string $engine, string $table, string $columns): void
    {
        if (! str_starts_with($table, 'probe_')) {
            Assert::fail("Probe tables must be named probe_*: {$table}");
        }

        $connection->statement("DROP TABLE IF EXISTS {$table}");

        $suffix = self::isPg($engine)
            ? ''
            : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE='.self::binCollation($engine);

        $connection->statement("CREATE TABLE {$table} ({$columns}){$suffix}");
        self::$tables[$connection->getName()][] = $table;
    }

    /**
     * End every open transaction, then drop the probe's tables, then disconnect. The
     * order matters: a DROP waits for the metadata lock of any session still inside a
     * transaction that read the table, and a lock probe leaves exactly such sessions.
     */
    public static function cleanup(): void
    {
        foreach (array_keys(self::$opened) as $name) {
            try {
                $connection = DB::connection($name);

                while ($connection->transactionLevel() > 0) {
                    $connection->rollBack();
                }
            } catch (Throwable) {
                // A session that cannot roll back is disconnected below, which ends its transaction.
            }

            if (! array_key_exists($name, self::$tables)) {
                DB::disconnect($name);
            }
        }

        foreach (self::$tables as $name => $tables) {
            try {
                $connection = DB::connection($name);

                foreach (array_reverse($tables) as $table) {
                    $connection->statement("DROP TABLE IF EXISTS {$table}");
                }
            } catch (Throwable $e) {
                fwrite(STDERR, "\n  probe cleanup on {$name}: ".ProbeReport::error($e)['message']."\n");
            }

            DB::disconnect($name);
        }

        self::$opened = [];
        self::$tables = [];
    }

    /**
     * @return array<string, mixed>
     */
    private static function config(string $engine, string $port): array
    {
        $common = [
            'host' => self::env('HOST') ?? '127.0.0.1',
            'port' => $port,
            'database' => self::env('DATABASE') ?? 'testing',
            'username' => self::env('USERNAME') ?? 'mozia_ci',
            'password' => self::env('PASSWORD') ?? '',
            'prefix' => '',
            'prefix_indexes' => true,
        ];

        if (self::isPg($engine)) {
            return $common + [
                'driver' => 'pgsql',
                'charset' => 'utf8',
                'search_path' => 'public',
                'sslmode' => 'prefer',
            ];
        }

        return $common + [
            'driver' => self::isMySql($engine) ? 'mysql' : 'mariadb',
            'unix_socket' => '',
            'charset' => 'utf8mb4',
            'collation' => self::binCollation($engine),
            'isolation_level' => 'READ COMMITTED',
            'timezone' => '+00:00',
            'strict' => true,
            'engine' => 'InnoDB',
            'options' => [],
        ];
    }

    private static function verify(string $engine, Connection $connection): void
    {
        if (isset(self::$verified[$engine])) {
            return;
        }

        $version = (string) $connection->scalar(self::isPg($engine) ? 'SHOW server_version' : 'SELECT VERSION()');
        $mariadb = stripos($version, 'mariadb') !== false;

        $matches = str_starts_with($version, self::SERIES[$engine])
            && (self::isPg($engine) || $mariadb === self::isMariaDb($engine));

        if (! $matches) {
            Assert::fail("probe_{$engine} answered as '{$version}', expected ".self::SERIES[$engine].'x'
                .(self::isMariaDb($engine) ? ' MariaDB' : '').'. The job maps engines to the wrong ports.');
        }

        self::$verified[$engine] = $version;
        ProbeReport::engine($engine, ['version' => $version, 'driver' => $connection->getDriverName()]);
    }

    private static function env(string $suffix): ?string
    {
        $value = getenv('PROBE_'.$suffix);

        return $value === false || $value === '' ? null : $value;
    }
}
