<?php

namespace Tests\Compatibility;

use App\Support\Database\Dialect\DialectResolver;
use App\Support\Database\Dialect\Engine;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Schema introspection and result recording for the fresh-install suite.
 *
 * Every accessor here is driver-aware, because the question "what did the migration chain
 * actually build" has a different answer per engine and no portable catalog covers it:
 * PostgreSQL keeps index metadata in pg_indexes, the MySQL family in
 * information_schema.statistics, and information_schema has no index metadata at all on
 * PostgreSQL -- a correction DB-01B got wrong and this class must not repeat.
 */
final class InstallReport
{
    /** @var array<string, mixed> */
    private static array $records = [];

    private static ?bool $installComplete = null;

    private static bool $emptyTargetVerified = false;

    /**
     * Refuse to run against anything not explicitly marked disposable.
     *
     * This suite runs `migrate` and, on retry, `migrate:fresh`. Pointed at a development
     * database that would be unrecoverable, so the opt-in is the database NAME rather than
     * a flag someone can set once and forget: a name has to be chosen per run.
     */
    /**
     * @param  bool  $requireEmpty  only the fresh-install suite may demand an empty target
     */
    public static function guardDisposableDatabase(bool $requireEmpty = false): void
    {
        $connection = DB::connection();
        $configured = (string) $connection->getDatabaseName();

        // The database the SERVER says we are in, not the one configuration claims. A
        // name read only from config proves nothing: a stale config cache, a DSN with an
        // embedded dbname, or a search_path can all point the session somewhere else, and
        // this suite runs migrate:fresh.
        $actual = (string) match (app(DialectResolver::class)->for($connection)->engine()) {
            Engine::Postgres => $connection->scalar('SELECT current_database()'),
            default => $connection->scalar('SELECT DATABASE()'),
        };

        if ($actual === '' || $actual !== $configured) {
            throw new RuntimeException(
                "INFRASTRUCTURE: Laravel is configured for '{$configured}' but the server reports "
                ."'{$actual}'. Refusing to run destructive tests against a target that cannot be "
                .'confirmed from both sides.'
            );
        }

        // A per-job unique marker, not a substring anyone might happen to have in a
        // development database name. CI generates DB_DISPOSABLE_TOKEN per run and names
        // the database after it, so the opt-in cannot be inherited by accident: a
        // developer database called "mozia_dbcompat_scratch" no longer qualifies.
        $token = (string) getenv('DB_DISPOSABLE_TOKEN');

        if ($token === '') {
            throw new RuntimeException(
                'INFRASTRUCTURE: DB_DISPOSABLE_TOKEN is not set. This suite runs migrate and '
                .'migrate:fresh and refuses to run without an explicit per-run disposable token.'
            );
        }

        if (! str_contains($actual, $token)) {
            throw new RuntimeException(
                "INFRASTRUCTURE: refusing to run against '{$actual}'. The database name must contain "
                ."the disposable token '{$token}' issued for this run. This suite destroys whatever "
                .'it is pointed at.'
            );
        }

        // Last line of defence: a database that already holds application data is not a
        // fresh disposable one, whatever it is called.
        //
        // Only the fresh-install suite, and only once.
        //
        // Emptiness is a precondition for installing, not for using what was installed.
        // Asserting it per test refused the state this suite had just created; asserting
        // it in the parity suite -- a separate process, run after the install populated
        // the database -- refused the state parity actually requires. Both failures read
        // as infrastructure faults on engines that were fine. The name and token checks
        // stay unconditional, because those can only change if something re-pointed the
        // connection mid-run, which is exactly what they exist to catch.
        if (! $requireEmpty || self::$emptyTargetVerified) {
            return;
        }

        self::$emptyTargetVerified = true;

        $preexisting = self::tableNames();
        $unexpected = array_values(array_diff($preexisting, ['migrations']));

        if ($unexpected !== []) {
            throw new RuntimeException(
                "INFRASTRUCTURE: '{$actual}' already contains ".count($unexpected).' application '
                .'table(s) ('.implode(', ', array_slice($unexpected, 0, 5)).'). A fresh-install '
                .'target must be empty; refusing to run.'
            );
        }
    }

    public static function detectDialect(string $configuredDriver, string $banner): string
    {
        if ($configuredDriver === 'pgsql') {
            return 'pgsql';
        }

        return stripos($banner, 'mariadb') !== false ? 'mariadb' : 'mysql';
    }

    public static function note(string $key, mixed $value = null): mixed
    {
        if ($value === null) {
            return self::$records[$key] ?? null;
        }

        return self::$records[$key] = $value;
    }

    public static function installIncomplete(): bool
    {
        if (self::$installComplete !== null) {
            return ! self::$installComplete;
        }

        $install = self::$records['install'] ?? null;

        return ! (self::$installComplete = (bool) ($install['complete'] ?? false));
    }

    /** @return array<int, string> every migration the chain should apply, in order */
    public static function migrationFiles(): array
    {
        $paths = array_merge(
            [database_path('migrations')],
            glob(base_path('Modules/*/database/migrations')) ?: [],
        );

        $names = [];
        foreach ($paths as $path) {
            foreach (glob($path.'/*.php') ?: [] as $file) {
                $names[] = basename($file, '.php');
            }
        }

        sort($names);

        return $names;
    }

    /** @return array<int, string> */
    public static function appliedMigrations(): array
    {
        try {
            return DB::table('migrations')->orderBy('migration')->pluck('migration')->all();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param  array<int, string>  $expected
     * @param  array<int, string>  $applied
     */
    public static function firstUnapplied(array $expected, array $applied): ?string
    {
        $done = array_flip($applied);

        foreach ($expected as $name) {
            if (! isset($done[$name])) {
                return $name;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public static function describeThrowable(Throwable $e): array
    {
        $described = [
            'class' => $e::class,
            'message' => self::tail($e->getMessage(), 6),
        ];

        $pdo = $e;
        while ($pdo !== null && ! $pdo instanceof PDOException) {
            $pdo = $pdo->getPrevious();
        }

        if ($pdo instanceof PDOException) {
            $described['sqlstate'] = $pdo->errorInfo[0] ?? null;
            $described['driver_code'] = $pdo->errorInfo[1] ?? null;
        }

        return $described;
    }

    /**
     * Re-running the chain after a partial install. Whether this recovers decides whether
     * an operator has a path forward or a manual cleanup.
     *
     * @return array<string, mixed>
     */
    public static function attemptRetry(): array
    {
        try {
            $code = Artisan::call('migrate', ['--force' => true]);

            return ['retry_exit_code' => $code, 'retry_succeeded' => $code === 0,
                'output_tail' => self::tail(Artisan::output(), 10)];
        } catch (Throwable $e) {
            return ['retry_succeeded' => false, 'failure' => self::describeThrowable($e)];
        }
    }

    /** @return array<int, string> */
    public static function tableNames(): array
    {
        try {
            $names = array_map(
                static fn (array $t): string => (string) ($t['name'] ?? ''),
                DB::connection()->getSchemaBuilder()->getTables(),
            );
            sort($names);

            return array_values(array_filter($names));
        } catch (Throwable) {
            return [];
        }
    }

    /** @return array<int, array<string, mixed>> */
    public static function columnsOf(string $table): array
    {
        try {
            return array_map(
                static fn (array $c): array => ['name' => $c['name'], 'type' => $c['type'], 'nullable' => $c['nullable']],
                DB::connection()->getSchemaBuilder()->getColumns($table),
            );
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Laravel 11+ exposes index introspection per driver, which is the portable path --
     * information_schema.statistics does not exist on PostgreSQL.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function indexesOf(string $table): array
    {
        try {
            return array_map(
                static fn (array $i): array => ['name' => $i['name'], 'columns' => $i['columns'],
                    'unique' => $i['unique'], 'primary' => $i['primary']],
                DB::connection()->getSchemaBuilder()->getIndexes($table),
            );
        } catch (Throwable) {
            return [];
        }
    }

    /** @return array<int, array<string, mixed>> */
    public static function foreignKeysOf(string $table): array
    {
        try {
            return array_map(
                static fn (array $f): array => ['columns' => $f['columns'], 'foreign_table' => $f['foreign_table'],
                    'foreign_columns' => $f['foreign_columns'], 'on_delete' => $f['on_delete']],
                DB::connection()->getSchemaBuilder()->getForeignKeys($table),
            );
        } catch (Throwable) {
            return [];
        }
    }

    /** @return array<int, string> */
    public static function primaryKeyOf(string $table): array
    {
        foreach (self::indexesOf($table) as $index) {
            if ($index['primary'] ?? false) {
                return (array) $index['columns'];
            }
        }

        return [];
    }

    public static function isPartitioned(string $table): bool
    {
        // D7: only an engine that partitions records can have a partitioned table.
        if (! app(DialectResolver::class)->for()->capabilities()->partitioning) {
            return false;
        }

        try {
            return (bool) DB::scalar(
                "SELECT count(*) FROM pg_class WHERE relname = ? AND relkind = 'p'",
                [$table],
            );
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  array<int, string>  $columns
     * @return array<string, string>
     */
    public static function jsonColumnTypes(string $table, array $columns): array
    {
        $types = [];
        foreach (self::columnsOf($table) as $column) {
            if (in_array($column['name'], $columns, true)) {
                $types[$column['name']] = (string) $column['type'];
            }
        }

        return $types;
    }

    public static function tail(string $text, int $lines): string
    {
        $all = preg_split('/\R/', trim($text)) ?: [];

        return implode("\n", array_slice($all, -$lines));
    }

    public static function write(): string
    {
        $dir = getenv('DB_COMPAT_REPORT_DIR') ?: sys_get_temp_dir();
        if (! is_dir($dir)) {
            mkdir($dir, 0o755, true);
        }

        $engine = self::$records['engine'] ?? [];
        $slug = ($engine['detected_dialect'] ?? 'unknown').'-'
            .preg_replace('/[^0-9A-Za-z.]+/', '_', (string) ($engine['server_banner'] ?? 'unknown'));

        $path = rtrim($dir, '/')."/fresh-install-{$slug}.json";
        file_put_contents($path, json_encode([
            'suite' => 'fresh-install',
            'generated_at' => gmdate('c'),
            'results' => self::$records,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        return $path;
    }
}
