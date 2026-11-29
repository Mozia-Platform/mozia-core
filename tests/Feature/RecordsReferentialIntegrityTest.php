<?php

use App\Models\User;
use App\Support\Database\SchemaIndexManager;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Collections\app\Services\CollectionService;
use Modules\Records\app\Models\Record;

/**
 * REL-07A -- the partitioned records table enforces its foreign keys again.
 *
 * 2026_02_14_000007 rebuilds records as a LIST-partitioned table with raw DDL. The rebuild
 * reproduces the columns and indexes but not the constraints, so on PostgreSQL -- and only
 * there, the migration is a no-op elsewhere -- records lost the keys 2026_02_13_000003 and
 * 2026_02_14_000005 gave them. A deleted collection then left its records behind.
 *
 * Ported from the private fix PG-INTEGRITY-03 (34752ba) and extended: the collection key is
 * composite (collection_id, app_id), so a record cannot name another app's collection, and
 * deleting a collection is one transaction.
 */
const RRI_MIGRATION = 'database/migrations/2026_11_09_000001_restore_records_foreign_keys_after_partitioning.php';

function rriForeignKeys(): array
{
    return DB::connection()->getSchemaBuilder()->getForeignKeys('records');
}

function rriHasForeignKey(string $column, string $foreignTable): bool
{
    foreach (rriForeignKeys() as $fk) {
        if (in_array($column, (array) $fk['columns'], true) && $fk['foreign_table'] === $foreignTable) {
            return true;
        }
    }

    return false;
}

/** The SQLSTATE of an integrity violation, or null if the statement unexpectedly succeeded. */
function rriViolation(callable $statement): ?string
{
    try {
        // A savepoint, so a violation does not abort the test's surrounding transaction.
        DB::transaction($statement);
    } catch (\Illuminate\Database\QueryException $e) {
        return $e->errorInfo[0] ?? null;
    }

    return null;
}

function rriApp(): array
{
    $owner = User::factory()->create(['email' => 'owner-'.uniqid().'@mozia-rri.io']);
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);

    return [$owner, $app];
}

function rriInsert(int $appId, int $collectionId, ?int $createdBy = null): void
{
    DB::table('records')->insert([
        'app_id' => $appId,
        'collection_id' => $collectionId,
        'created_by' => $createdBy,
        'data' => json_encode(['n' => 1]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function rriMigration(): object
{
    return require base_path(RRI_MIGRATION);
}

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('records is partitioned, and lost its keys, on PostgreSQL only');
    }
});

// --- presence ---------------------------------------------------------------------------

it('declares the foreign keys records had before partitioning', function (): void {
    expect(rriHasForeignKey('app_id', 'apps'))->toBeTrue()
        ->and(rriHasForeignKey('collection_id', 'collections'))->toBeTrue()
        ->and(rriHasForeignKey('created_by', 'app_users'))->toBeTrue();
});

it('ties a record to a collection of the SAME app', function (): void {
    $keys = collect(rriForeignKeys())->firstWhere('foreign_table', 'collections');

    expect($keys)->not->toBeNull()
        ->and($keys['columns'])->toBe(['collection_id', 'app_id'])
        ->and($keys['foreign_columns'])->toBe(['id', 'app_id'])
        ->and(strtolower($keys['on_delete']))->toBe('cascade');
});

// --- enforcement ------------------------------------------------------------------------

it('rejects a record whose app does not exist', function (): void {
    [, $app] = rriApp();
    $collection = Collection::factory()->create(['app_id' => $app->id]);

    expect(rriViolation(fn () => rriInsert(987654321, $collection->id)))->toBe('23503');
});

it('rejects a record whose collection does not exist', function (): void {
    [, $app] = rriApp();

    expect(rriViolation(fn () => rriInsert($app->id, 987654321)))->toBe('23503');
});

it('rejects a record that names another app\'s collection', function (): void {
    [, $mine] = rriApp();
    [, $theirs] = rriApp();
    $foreign = Collection::factory()->create(['app_id' => $theirs->id]);

    expect(rriViolation(fn () => rriInsert($mine->id, $foreign->id)))->toBe('23503')
        ->and(DB::table('records')->where('collection_id', $foreign->id)->count())->toBe(0);
});

it('rejects moving a record into another app\'s collection', function (): void {
    [, $mine] = rriApp();
    [, $theirs] = rriApp();
    $collection = Collection::factory()->create(['app_id' => $mine->id]);
    $foreign = Collection::factory()->create(['app_id' => $theirs->id]);
    $record = Record::factory()->create(['app_id' => $mine->id, 'collection_id' => $collection->id, 'data' => ['n' => 1]]);

    expect(rriViolation(fn () => DB::table('records')->where('id', $record->id)->update(['app_id' => $theirs->id])))
        ->toBe('23503');
});

it('rejects a record whose created_by app user does not exist, and accepts a null one', function (): void {
    [, $app] = rriApp();
    $collection = Collection::factory()->create(['app_id' => $app->id]);

    expect(rriViolation(fn () => rriInsert($app->id, $collection->id, 987654321)))->toBe('23503');

    rriInsert($app->id, $collection->id, null);
    expect(DB::table('records')->where('collection_id', $collection->id)->count())->toBe(1);
});

it('nulls created_by when the app user is deleted, without removing the record', function (): void {
    [, $app] = rriApp();
    $collection = Collection::factory()->create(['app_id' => $app->id]);
    $author = AppUser::factory()->create(['app_id' => $app->id]);
    $record = Record::factory()->create([
        'app_id' => $app->id, 'collection_id' => $collection->id, 'created_by' => $author->id, 'data' => ['n' => 1],
    ]);

    DB::table('app_users')->where('id', $author->id)->delete();

    $row = DB::table('records')->where('id', $record->id)->first();
    expect($row)->not->toBeNull()->and($row->created_by)->toBeNull();
});

// --- deleting collections ---------------------------------------------------------------

it('deletes an empty collection', function (): void {
    [$owner, $app] = rriApp();
    $collection = Collection::factory()->create(['app_id' => $app->id]);

    $this->actingAs($owner, 'sanctum')
        ->deleteJson("/api/apps/{$app->id}/collections/{$collection->id}")
        ->assertOk();

    expect(Collection::query()->whereKey($collection->id)->exists())->toBeFalse();
});

it('deletes a collection together with its records and leaves every other collection alone', function (): void {
    [$owner, $app] = rriApp();
    [, $otherApp] = rriApp();
    $doomed = Collection::factory()->create(['app_id' => $app->id]);
    $sibling = Collection::factory()->create(['app_id' => $app->id]);
    $elsewhere = Collection::factory()->create(['app_id' => $otherApp->id]);

    Record::factory()->count(3)->create(['app_id' => $app->id, 'collection_id' => $doomed->id, 'data' => ['n' => 1]]);
    $trashed = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $doomed->id, 'data' => ['n' => 2]]);
    $trashed->delete(); // soft-deleted rows are records of the collection too
    $kept = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $sibling->id, 'data' => ['n' => 3]]);
    $theirs = Record::factory()->create(['app_id' => $otherApp->id, 'collection_id' => $elsewhere->id, 'data' => ['n' => 4]]);
    DB::table('record_versions')->insert([
        'record_id' => $trashed->id, 'collection_id' => $doomed->id, 'app_id' => $app->id,
        'data' => json_encode(['n' => 2]), 'operation' => 'created', 'created_at' => now(),
    ]);

    $this->actingAs($owner, 'sanctum')
        ->deleteJson("/api/apps/{$app->id}/collections/{$doomed->id}")
        ->assertOk();

    expect(DB::table('records')->where('collection_id', $doomed->id)->count())->toBe(0)
        ->and(DB::table('records')->where('id', $kept->id)->exists())->toBeTrue()
        ->and(DB::table('records')->where('id', $theirs->id)->exists())->toBeTrue()
        // Version history is not a foreign-key child; retention decides its fate (REL-07B).
        ->and(DB::table('record_versions')->where('collection_id', $doomed->id)->count())->toBe(1);
});

it('rolls a failed collection delete back completely: collection, records and field indexes', function (): void {
    [, $app] = rriApp();
    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'schema' => ['fields' => [['name' => 'sku', 'type' => 'string', 'indexed' => true]]],
    ]);
    $indexes = app(SchemaIndexManager::class);
    $indexes->sync($collection);
    $indexName = $indexes->indexName($collection->id, 'sku', 'string');
    Record::factory()->count(2)->create(['app_id' => $app->id, 'collection_id' => $collection->id, 'data' => ['sku' => 'a']]);

    expect(DB::table('pg_indexes')->where('indexname', $indexName)->exists())->toBeTrue();

    // Fails after the row is gone and the cascade has run, as any later step could.
    Collection::deleted(function (): void {
        throw new RuntimeException('simulated failure after the delete');
    });

    expect(fn () => app(CollectionService::class)->delete($collection))
        ->toThrow(RuntimeException::class, 'simulated failure');

    expect(Collection::query()->whereKey($collection->id)->exists())->toBeTrue()
        ->and(DB::table('records')->where('collection_id', $collection->id)->count())->toBe(2)
        ->and(DB::table('pg_indexes')->where('indexname', $indexName)->exists())->toBeTrue();
});

// --- partitions -------------------------------------------------------------------------

it('enforces the keys in a per-collection partition as well as in the default one', function (): void {
    [, $app] = rriApp();
    $collection = Collection::factory()->create(['app_id' => $app->id]);
    // What PartitionManager::createPartition() does once a collection exists.
    DB::statement("CREATE TABLE records_collection_{$collection->id} PARTITION OF records FOR VALUES IN ({$collection->id})");
    Record::factory()->create(['app_id' => $app->id, 'collection_id' => $collection->id, 'data' => ['n' => 1]]);

    $partitions = DB::select(
        "SELECT c.relname, (SELECT count(*) FROM pg_constraint pc WHERE pc.conrelid = c.oid AND pc.contype = 'f') AS fk_count
           FROM pg_class c JOIN pg_inherits i ON i.inhrelid = c.oid
          WHERE i.inhparent = 'records'::regclass"
    );

    expect(collect($partitions)->pluck('relname'))->toContain('records_default', "records_collection_{$collection->id}");
    foreach ($partitions as $partition) {
        expect((int) $partition->fk_count)->toBe(3, "partition {$partition->relname} lacks the foreign keys");
    }

    expect(rriViolation(fn () => rriInsert(987654321, $collection->id)))->toBe('23503');

    DB::table('collections')->where('id', $collection->id)->delete();
    expect(DB::table("records_collection_{$collection->id}")->count())->toBe(0);
});

it('keeps records partitioned, with the composite primary key intact', function (): void {
    $relkind = DB::scalar("SELECT relkind::text FROM pg_class WHERE relname = 'records'");
    $pk = DB::scalar("SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conrelid = 'records'::regclass AND contype = 'p'");

    expect($relkind)->toBe('p')->and($pk)->toBe('PRIMARY KEY (id, collection_id)');
});

// --- the migration on existing data -----------------------------------------------------

it('refuses to add the keys over orphaned rows, naming them and changing nothing', function (): void {
    [, $app] = rriApp();
    [, $otherApp] = rriApp();
    $foreign = Collection::factory()->create(['app_id' => $otherApp->id]);
    $migration = rriMigration();
    $migration->down();
    rriInsert($app->id, 888888);        // collection gone
    rriInsert($app->id, $foreign->id);  // another app's collection
    rriInsert(777777, $foreign->id);    // app gone (and so not that collection's app)

    try {
        $migration->up();
        $this->fail('the migration added keys over orphaned rows');
    } catch (RuntimeException $e) {
        expect($e->getMessage())
            ->toContain('1 record(s) whose app_id has no matching apps.id')
            ->toContain('3 record(s) whose (collection_id, app_id) has no matching collections (id, app_id)')
            ->toContain('mozia:records-orphans');
    }

    expect(rriForeignKeys())->toBe([])
        ->and(DB::table('records')->whereIn('collection_id', [888888, $foreign->id])->count())->toBe(3);
});

it('rolls back to exactly the pre-REL-07A schema and re-applies cleanly', function (): void {
    $migration = rriMigration();

    $migration->down();
    expect(rriForeignKeys())->toBe([])
        ->and(DB::scalar("SELECT count(*) FROM pg_constraint WHERE conname = 'collections_id_app_id_unique'"))->toBe(0);

    $migration->up();
    $migration->up(); // idempotent
    expect(count(rriForeignKeys()))->toBe(3);
});

it('reports orphaned rows read-only', function (): void {
    [, $app] = rriApp();
    rriMigration()->down();
    rriInsert($app->id, 888888);

    $this->artisan('mozia:records-orphans')
        ->expectsOutputToContain('(collection_id, app_id)')
        ->expectsOutputToContain('Nothing was changed')
        ->assertExitCode(1);

    expect(DB::table('records')->where('collection_id', 888888)->count())->toBe(1);
});

it('reports a clean database as clean', function (): void {
    $this->artisan('mozia:records-orphans')
        ->expectsOutputToContain('No orphaned records')
        ->assertExitCode(0);
});
