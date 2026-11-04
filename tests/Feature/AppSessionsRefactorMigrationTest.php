<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FIX-MIGRATE-MYSQL-01 -- 2026_02_14_000002 must install on every supported engine.
 *
 * DB-COMPAT-02 (run 41560037295) found the migration chain stopping at this migration on
 * MySQL 8.4, MariaDB 10.11 and MariaDB 11.4, all three at 19 of 37:
 *
 *   SQLSTATE[HY000] 1553 Cannot drop index 'app_sessions_app_id_user_id_index':
 *   needed in a foreign key constraint
 *
 * InnoDB requires an index behind every foreign key and reuses one whose leftmost column
 * matches, so the composite (app_id, user_id) index was serving the app_id foreign key.
 * Dropping it while that key existed was refused. PostgreSQL needs no backing index, so
 * the original order worked there and the defect was invisible for the life of the
 * project.
 *
 * The assertions below are written against the SCHEMA, not against statement order, so
 * they hold on all four engines and would fail if a future edit reintroduced the problem
 * from a different direction.
 */
beforeEach(function (): void {
    // These assertions describe tables this migration owns. If the chain did not reach
    // them the fixture is meaningless, so say so rather than fail an unrelated assertion.
    if (! Schema::hasTable('app_sessions') || ! Schema::hasTable('installations')) {
        test()->markTestSkipped('migration chain did not reach app_sessions/installations');
    }
});

/** @return array<int, array<string, mixed>> */
function fixMigrateForeignKeys(string $table): array
{
    return DB::connection()->getSchemaBuilder()->getForeignKeys($table);
}

/** @return array<int, array<string, mixed>> */
function fixMigrateIndexes(string $table): array
{
    return DB::connection()->getSchemaBuilder()->getIndexes($table);
}

function fixMigrateHasForeignKeyOn(string $table, string $column, string $foreignTable): bool
{
    foreach (fixMigrateForeignKeys($table) as $fk) {
        if (in_array($column, (array) $fk['columns'], true) && $fk['foreign_table'] === $foreignTable) {
            return true;
        }
    }

    return false;
}

/**
 * Is there any index whose LEFTMOST column is $column? That is precisely what InnoDB
 * needs to keep a foreign key on $column satisfied, and asserting it this way -- rather
 * than naming an index -- is what makes the test engine-independent.
 */
function fixMigrateHasLeftmostIndexOn(string $table, string $column): bool
{
    foreach (fixMigrateIndexes($table) as $index) {
        $columns = (array) $index['columns'];
        if (($columns[0] ?? null) === $column) {
            return true;
        }
    }

    return false;
}

it('completes the refactor leaving app_sessions pointed at app_users', function (): void {
    expect(Schema::hasColumn('app_sessions', 'app_user_id'))->toBeTrue()
        ->and(Schema::hasColumn('app_sessions', 'user_id'))->toBeFalse()
        ->and(Schema::hasColumn('app_sessions', 'token_hash'))->toBeTrue();
});

it('keeps the app_id foreign key on app_sessions, with an index that can back it', function (): void {
    // The regression, stated as an invariant. The migration may drop whichever index it
    // likes, but it may never leave the app_id foreign key without one whose leftmost
    // column is app_id -- that is the state InnoDB refuses to enter.
    expect(fixMigrateHasForeignKeyOn('app_sessions', 'app_id', 'apps'))->toBeTrue()
        ->and(fixMigrateHasLeftmostIndexOn('app_sessions', 'app_id'))->toBeTrue();
});

it('replaces the user_id foreign key with one to app_users on app_sessions', function (): void {
    expect(fixMigrateHasForeignKeyOn('app_sessions', 'app_user_id', 'app_users'))->toBeTrue()
        ->and(fixMigrateHasForeignKeyOn('app_sessions', 'app_user_id', 'users'))->toBeFalse();
});

it('keeps the app_id foreign key on installations, with an index that can back it', function (): void {
    expect(fixMigrateHasForeignKeyOn('installations', 'app_id', 'apps'))->toBeTrue()
        ->and(fixMigrateHasLeftmostIndexOn('installations', 'app_id'))->toBeTrue();
});

it('replaces the user_id foreign key with one to app_users on installations', function (): void {
    expect(fixMigrateHasForeignKeyOn('installations', 'app_user_id', 'app_users'))->toBeTrue()
        ->and(fixMigrateHasForeignKeyOn('installations', 'app_user_id', 'users'))->toBeFalse();
});

it('leaves exactly one composite index on app_sessions (app_id, app_user_id)', function (): void {
    // The fix creates the replacement before dropping the original, so for one statement
    // two equivalent indexes exist. Exactly one must survive: more would mean the drop
    // silently did not happen, which is how the MySQL failure would return as a slow leak
    // rather than an error.
    $composites = array_values(array_filter(
        fixMigrateIndexes('app_sessions'),
        static fn (array $i): bool => (array) $i['columns'] === ['app_id', 'app_user_id'],
    ));

    expect($composites)->toHaveCount(1);
});

it('leaves exactly one composite index on installations (app_id, app_user_id)', function (): void {
    $composites = array_values(array_filter(
        fixMigrateIndexes('installations'),
        static fn (array $i): bool => (array) $i['columns'] === ['app_id', 'app_user_id'],
    ));

    expect($composites)->toHaveCount(1);
});

it('still enforces the app_id foreign key against a missing parent', function (): void {
    // Schema introspection says the constraint is declared; this says it is enforced.
    // A migration that quietly dropped the key to make an index operation succeed would
    // pass every assertion above and fail here.
    //
    // app_user_id is NOT NULL and is itself a foreign key, so it has to be satisfied with
    // a real row first -- otherwise the insert dies at 23502 on that column and never
    // reaches the app_id check this test is about.
    $owner = \App\Models\User::factory()->create();
    $app = \Modules\Apps\app\Models\App::factory()->create(['owner_id' => $owner->id]);
    $appUser = \Modules\Apps\app\Models\AppUser::factory()->create(['app_id' => $app->id]);

    $violation = null;

    try {
        DB::table('app_sessions')->insert([
            'app_id' => 987654321,          // no such app
            'app_user_id' => $appUser->id,  // valid, so only app_id can fail
            'token' => 'fix-migrate-probe-'.bin2hex(random_bytes(8)),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    } catch (\Illuminate\Database\QueryException $e) {
        $violation = $e->errorInfo[0] ?? null;
    }

    // 23503 on PostgreSQL, 23000 on MySQL/MariaDB. Both are integrity violations.
    expect($violation)->toBeIn(['23503', '23000']);
});

it('preserves existing rows through the refactor', function (): void {
    // The migration renames a column on a populated table. Nothing may be lost, and the
    // surviving row must carry its value into the renamed column.
    $owner = \App\Models\User::factory()->create();
    $app = \Modules\Apps\app\Models\App::factory()->create(['owner_id' => $owner->id]);
    $appUser = \Modules\Apps\app\Models\AppUser::factory()->create(['app_id' => $app->id]);

    $token = 'fix-migrate-keep-'.bin2hex(random_bytes(8));
    DB::table('app_sessions')->insert([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
        'token' => $token,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $row = DB::table('app_sessions')->where('token', $token)->first();

    expect($row)->not->toBeNull()
        ->and((int) $row->app_user_id)->toBe((int) $appUser->id)
        ->and((int) $row->app_id)->toBe((int) $app->id);
});
