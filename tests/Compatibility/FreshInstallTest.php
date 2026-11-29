<?php

use App\Support\Database\Dialect\DialectResolver;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Compatibility\InstallReport;
use Tests\TestCase;

/**
 * DB-COMPAT-02 -- does Mozia's existing migration chain install at all?
 *
 * DB-COMPAT-01 characterised the engines with raw SQL. It could not say whether Mozia
 * installs on them, because it never ran a migration. This does, against whatever engine
 * the job points it at, and reports where it stops.
 *
 * Nothing here edits a migration to make an install succeed. A failure is the finding: the
 * first failing migration, its SQLSTATE and SQL, what reached the schema before it, and
 * whether a retry is safe. Those are the inputs to a decision about supporting the engine,
 * and a harness that patched around them would destroy the evidence it exists to collect.
 *
 * The database is disposable and named by the job. These tests never touch an existing
 * database: a `migrate:fresh` against a development database would be unrecoverable, so
 * the guard below refuses to run unless the target name is explicitly marked disposable.
 */
// A real application, but deliberately NOT RefreshDatabase: that trait assumes the
// migrations already work, which is the question under test.
uses(TestCase::class);

// beforeEach, not beforeAll: the application is not booted at beforeAll time, so the DB
// facade has no root and the guard could not read the database it is guarding.
beforeEach(function (): void {
    InstallReport::guardDisposableDatabase(requireEmpty: true);
});

afterAll(function (): void {
    $path = InstallReport::write();
    fwrite(STDERR, "\n  fresh-install report written to {$path}\n");
});

it('records the engine it is installing against', function (): void {
    $connection = DB::connection();
    $banner = (string) $connection->getPdo()->getAttribute(PDO::ATTR_SERVER_VERSION);

    InstallReport::note('engine', [
        'configured_driver' => $connection->getDriverName(),
        'server_banner' => $banner,
        'detected_dialect' => InstallReport::detectDialect($connection->getDriverName(), $banner),
        'database' => $connection->getDatabaseName(),
    ]);

    // Laravel reports the CONFIGURED driver, so a MariaDB server configured as `mysql`
    // reports 'mysql'. Recorded rather than asserted, because the mismatch is itself one
    // of the findings this suite exists to surface.
    expect($connection->getDatabaseName())->not->toBeEmpty();
});

it('installs the complete migration chain, or reports exactly where it stops', function (): void {
    $migrations = InstallReport::migrationFiles();
    InstallReport::note('chain', ['total_migrations' => count($migrations)]);

    $exitCode = null;
    $output = '';
    $failure = null;

    try {
        $exitCode = Artisan::call('migrate', ['--force' => true]);
        $output = Artisan::output();
    } catch (\Throwable $e) {
        $output = Artisan::output();
        $failure = InstallReport::describeThrowable($e);
    }

    $applied = InstallReport::appliedMigrations();
    $firstMissing = InstallReport::firstUnapplied($migrations, $applied);

    InstallReport::note('install', [
        'exit_code' => $exitCode,
        'applied_count' => count($applied),
        'expected_count' => count($migrations),
        'complete' => $firstMissing === null,
        'first_failing_migration' => $firstMissing,
        'failure' => $failure,
        'output_tail' => InstallReport::tail($output, 25),
    ]);

    if ($firstMissing !== null) {
        // Partial-install forensics. Whether a half-finished chain left schema behind
        // decides whether an operator can simply re-run `migrate`, and the two engine
        // families differ: PostgreSQL wraps each migration in a transaction, the MySQL
        // family commits DDL implicitly.
        InstallReport::note('partial_state', [
            'tables_present' => InstallReport::tableNames(),
            'retry_outcome' => InstallReport::attemptRetry(),
        ]);
    }

    InstallReport::note('schema', [
        'tables' => InstallReport::tableNames(),
        'records_columns' => InstallReport::columnsOf('records'),
        'records_indexes' => InstallReport::indexesOf('records'),
        'records_foreign_keys' => InstallReport::foreignKeysOf('records'),
    ]);

    // The assertion is deliberately the whole point: an engine Mozia cannot install on is
    // not a candidate, whatever its JSON semantics turn out to be.
    expect($firstMissing)->toBeNull(
        "migration chain stopped at {$firstMissing}; see the fresh-install report for SQLSTATE and SQL"
    );
});

it('creates the core tables the application depends on', function (): void {
    // Only meaningful once the chain completed; skipped rather than failed otherwise so
    // the report distinguishes "install failed" from "install succeeded but is wrong".
    $expected = ['users', 'apps', 'collections', 'records', 'files', 'app_users', 'app_keys', 'app_sessions'];
    $missing = array_values(array_filter($expected, fn (string $t): bool => ! Schema::hasTable($t)));

    InstallReport::note('core_tables', ['expected' => $expected, 'missing' => $missing]);

    expect($missing)->toBe([]);
})->skip(
    fn (): bool => ! Schema::hasTable('migrations') || InstallReport::installIncomplete(),
    'install did not complete; dependent assertions are BLOCKED rather than failed',
);

it('reports the driver-specific shape of the records table', function (): void {
    // Not an assertion of sameness. PG-INTEGRITY-01 established that `records` already
    // diverges by engine -- the partition migration rebuilds it without foreign keys on
    // PostgreSQL and no-ops elsewhere -- so this records the shape each engine ends up
    // with rather than pretending one is correct.
    InstallReport::note('records_shape', [
        'is_partitioned' => InstallReport::isPartitioned('records'),
        'foreign_key_count' => count(InstallReport::foreignKeysOf('records')),
        'primary_key' => InstallReport::primaryKeyOf('records'),
        'json_column_types' => InstallReport::jsonColumnTypes('records', ['data', 'acl']),
    ]);

    expect(InstallReport::note('records_shape'))->not->toBeNull();
})->skip(
    fn (): bool => ! Schema::hasTable('records'),
    'records table absent; install did not reach it',
);

it('installs the 1.2.0 integrity and temporal shape: composite collection key, and no MySQL-family timestamp', function (): void {
    // P8 and D6 (DB-10). PostgreSQL gets the composite key from REL-07A and keeps its
    // `timestamp` columns; the MySQL family gets the key from 2026_12_01_000001 and only
    // DATETIME columns, from Core's connection grammar.
    $engine = app(DialectResolver::class)->for()->engine();
    $composite = collect(InstallReport::foreignKeysOf('records'))->contains(
        fn (array $fk): bool => $fk['columns'] === ['collection_id', 'app_id']
            && $fk['foreign_table'] === 'collections' && $fk['foreign_columns'] === ['id', 'app_id'],
    );

    $timestampColumns = [];

    if ($engine->isMySqlFamily()) {
        $database = DB::connection()->getDatabaseName();

        foreach (DB::connection()->getSchemaBuilder()->getTables($database) as $table) {
            foreach (DB::connection()->getSchemaBuilder()->getColumns($table['name']) as $column) {
                if (strtolower((string) $column['type_name']) === 'timestamp') {
                    $timestampColumns[] = "{$table['name']}.{$column['name']}";
                }
            }
        }
    }

    InstallReport::note('integrity_temporal', [
        'engine' => $engine->value,
        'records_composite_collection_key' => $composite,
        'mysql_family_timestamp_columns' => $timestampColumns,
    ]);

    expect($composite)->toBeTrue('records lacks the (collection_id, app_id) -> collections (id, app_id) key')
        ->and($timestampColumns)->toBe([]);
})->skip(
    fn (): bool => ! Schema::hasTable('migrations') || InstallReport::installIncomplete()
        || ! app(DialectResolver::class)->for()->engine()->isSupported(),
    'install did not complete, or the engine is not supported',
);
