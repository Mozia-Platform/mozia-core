<?php

use App\Support\Database\Dialect\DialectResolver;
use App\Support\Database\Dialect\Engine;
use App\Support\Database\RecordIntegrity;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;

/*
|--------------------------------------------------------------------------
| P8 (Core 1.2.0) -- a record names a collection of its own app, on every engine
|--------------------------------------------------------------------------
|
| REL-07A gave PostgreSQL the composite key (collection_id, app_id) -> collections
| (id, app_id). 2026_12_01_000001 gives the MySQL family the same key, under the same name.
|
| These tests run inside RefreshDatabase's transaction, and DDL on MySQL and MariaDB
| commits implicitly, so they never run a migration step that changes the schema. They
| assert the migrated schema, the migration's refusal (which comes before any DDL), and
| that a re-run issues no DDL.
*/

const CFK_MIGRATION = 'database/migrations/2026_12_01_000001_mysql_family_records_composite_foreign_key.php';

function cfkEngine(): Engine
{
    return app(DialectResolver::class)->for()->engine();
}

function cfkMigration(): object
{
    return require base_path(CFK_MIGRATION);
}

/** @return array{name: string, columns: list<string>, table: string, references: list<string>, on_delete: string, nullable: bool} */
function cfkKey(): array
{
    return collect(RecordIntegrity::KEYS)->first(fn (array $key): bool => count($key['columns']) > 1);
}

function cfkInsert(int $appId, int $collectionId): void
{
    DB::table('records')->insert([
        'app_id' => $appId,
        'collection_id' => $collectionId,
        'data' => json_encode(['n' => 1]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/** The SQLSTATE of the refusal, or null if the statement succeeded. */
function cfkViolation(callable $statement): ?string
{
    try {
        // A savepoint, so the violation does not abort the test's transaction.
        DB::transaction($statement);
    } catch (QueryException $e) {
        return $e->errorInfo[0] ?? null;
    }

    return null;
}

/** Statements run while $run runs, lowercased. */
function cfkStatements(callable $run): array
{
    $statements = [];
    $listening = true;

    DB::listen(function ($query) use (&$statements, &$listening): void {
        if ($listening) {
            $statements[] = strtolower($query->sql);
        }
    });

    $run();
    $listening = false;

    return $statements;
}

test('records carry the composite collection key on every supported engine', function (): void {
    $key = cfkKey();
    $found = collect(Schema::getForeignKeys('records'))
        ->first(fn (array $fk): bool => strcasecmp((string) $fk['name'], $key['name']) === 0);

    expect($found)->not->toBeNull()
        ->and($found['columns'])->toBe(['collection_id', 'app_id'])
        ->and($found['foreign_table'])->toBe('collections')
        ->and($found['foreign_columns'])->toBe(['id', 'app_id'])
        ->and(strtolower((string) $found['on_delete']))->toBe('cascade')
        ->and(collect(Schema::getIndexes('collections'))->contains(
            fn (array $index): bool => strcasecmp($index['name'], RecordIntegrity::COLLECTION_APP_UNIQUE) === 0 && $index['unique'],
        ))->toBeTrue();
})->skip(fn (): bool => ! cfkEngine()->isSupported(), 'not a supported engine');

test('a record cannot name another app\'s collection, and a collection delete takes its records', function (): void {
    $app = App::factory()->create();
    $other = App::factory()->create();
    $mine = Collection::factory()->create(['app_id' => $app->id]);
    $theirs = Collection::factory()->create(['app_id' => $other->id]);

    // PostgreSQL 23503; MySQL and MariaDB report a foreign-key failure as 23000.
    expect(cfkViolation(fn () => cfkInsert($app->id, $theirs->id)))->toBe(cfkEngine() === Engine::Postgres ? '23503' : '23000');

    cfkInsert($app->id, $mine->id);
    DB::table('collections')->where('id', $mine->id)->delete();

    expect(DB::table('records')->where('collection_id', $mine->id)->count())->toBe(0);
})->skip(fn (): bool => ! cfkEngine()->isSupported(), 'not a supported engine');

test('the migration does nothing on PostgreSQL', function (): void {
    $migration = cfkMigration();

    // REL-07A owns PostgreSQL's keys. This migration asks the dialect and stops.
    expect(cfkStatements(fn () => $migration->up()))->toBe([])
        ->and(cfkStatements(fn () => $migration->down()))->toBe([]);
})->skip(fn (): bool => cfkEngine() !== Engine::Postgres, 'PostgreSQL only');

test('a re-run on the MySQL family finds the keys in place and changes nothing', function (): void {
    $statements = cfkStatements(fn () => cfkMigration()->up());

    expect(collect($statements)->filter(fn (string $sql): bool => str_starts_with($sql, 'alter table'))->all())->toBe([]);
})->skip(fn (): bool => ! cfkEngine()->isMySqlFamily(), 'MySQL family only');

test('over a violating row the MySQL-family migration refuses before any DDL, and orphans names the row', function (): void {
    $app = App::factory()->create();
    $other = App::factory()->create();
    $theirs = Collection::factory()->create(['app_id' => $other->id]);

    // Only a row written while the key did not hold can violate it: SET FOREIGN_KEY_CHECKS
    // is a session setting, not DDL, so the test's transaction survives it.
    Schema::disableForeignKeyConstraints();

    try {
        cfkInsert($app->id, $theirs->id);
    } finally {
        Schema::enableForeignKeyConstraints();
    }

    $refusal = null;
    $statements = cfkStatements(function () use (&$refusal): void {
        try {
            cfkMigration()->up();
        } catch (RuntimeException $e) {
            $refusal = $e->getMessage();
        }
    });

    expect($refusal)->not->toBeNull('the migration ran over a violating row')
        ->toContain('1 record(s) whose (collection_id, app_id) has no matching collections (id, app_id)')
        ->toContain('mozia:records-orphans')
        ->toContain('Nothing was changed')
        ->and(collect($statements)->filter(fn (string $sql): bool => str_starts_with($sql, 'alter table'))->all())->toBe([])
        ->and(DB::table('records')->where('collection_id', $theirs->id)->count())->toBe(1);

    $this->artisan('mozia:records-orphans')
        ->expectsOutputToContain('(collection_id, app_id)')
        ->expectsOutputToContain('Nothing was changed')
        ->assertExitCode(1);
})->skip(fn (): bool => ! cfkEngine()->isMySqlFamily(), 'MySQL family only');

test('the orphans report runs on every supported engine and calls a clean database clean', function (): void {
    $this->artisan('mozia:records-orphans')
        ->expectsOutputToContain('No orphaned records')
        ->assertExitCode(0);
})->skip(fn (): bool => ! cfkEngine()->isSupported(), 'not a supported engine');
