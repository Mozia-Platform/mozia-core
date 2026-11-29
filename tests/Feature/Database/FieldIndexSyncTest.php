<?php

use App\Support\Database\SchemaIndexManager;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;

/**
 * R2-F1 / R2-F1b -- syncing one collection's field indexes leaves every other collection's
 * alone, and a second sync changes nothing.
 *
 * The read of existing indexes used `LIKE 'idx_records_c<id>_%'`, where `_` matches any
 * character, so collection 1 claimed collection 12's indexes and dropped them as undesired;
 * and a field whose name is not its own slug, or whose index name passed 63 bytes, never
 * matched the name PostgreSQL stored, so every sync dropped and recreated it.
 *
 * Field indexes exist only on PostgreSQL (D5); elsewhere SchemaIndexManager is a no-op and
 * AdvancedArchitectureTest covers that.
 */
beforeEach(function (): void {
    $this->indexes = app(SchemaIndexManager::class);

    if (! $this->indexes->isSupported()) {
        $this->markTestSkipped('D5: field indexes are applied on PostgreSQL only.');
    }

    $owner = \App\Models\User::factory()->create();
    $this->moziaApp = App::factory()->create(['owner_id' => $owner->id]);
});

/** A collection with a fixed id, so the ids can be chosen to share a LIKE prefix. */
function fisCollection(int $id, array $fields): Collection
{
    $collection = Collection::factory()->make([
        'app_id' => test()->moziaApp->id,
        'schema' => ['fields' => $fields],
    ]);
    $collection->id = $id;
    $collection->save();

    return $collection;
}

/** @return array<int, string> this collection's index names in pg_indexes, sorted */
function fisIndexes(int $collectionId): array
{
    return DB::table('pg_indexes')
        ->where('tablename', 'records')
        ->pluck('indexname')
        ->filter(fn (string $name): bool => preg_match('/^idx_records_c'.$collectionId.'t?h?_/', $name) === 1)
        ->sort()->values()->all();
}

it('does not drop collection 12s indexes when collection 1 is synced', function (): void {
    // 7001 and 70012: `idx_records_c7001_%` matched `idx_records_c70012_...` (`_` = '2').
    $one = fisCollection(7001, [['name' => 'n', 'type' => 'number', 'indexed' => true]]);
    $twelve = fisCollection(70012, [
        ['name' => 'n', 'type' => 'number', 'indexed' => true],
        ['name' => 'title', 'type' => 'string', 'indexed' => true],
    ]);

    $this->indexes->sync($twelve);
    $twelveIndexes = fisIndexes(70012);
    expect($twelveIndexes)->toBe([
        $this->indexes->indexName(70012, 'n', 'number'),
        $this->indexes->indexName(70012, 'title', 'string'),
    ]);

    $this->indexes->sync($one);

    expect(fisIndexes(70012))->toBe($twelveIndexes)
        ->and(fisIndexes(7001))->toBe([$this->indexes->indexName(7001, 'n', 'number')]);

    // Removing collection 1's index touches only collection 1.
    $one->update(['schema' => ['fields' => [['name' => 'n', 'type' => 'number']]]]);
    $this->indexes->sync($one->fresh());

    expect(fisIndexes(7001))->toBe([])
        ->and(fisIndexes(70012))->toBe($twelveIndexes);
});

it('syncs a second time without dropping or creating anything', function (): void {
    $collection = fisCollection(7002, [
        ['name' => 'x', 'type' => 'string', 'indexed' => true],
        ['name' => 'x_c', 'type' => 'number', 'indexed' => true],
        ['name' => 'Name', 'type' => 'string', 'indexed' => true],
        ['name' => 'author.name', 'type' => 'string', 'indexed' => true],
        ['name' => 'author_name', 'type' => 'string', 'indexed' => true],
        ['name' => str_repeat('long_field_', 7), 'type' => 'number', 'indexed' => true],
    ]);

    $this->indexes->sync($collection);
    expect(fisIndexes(7002))->toHaveCount(6);

    $ddl = [];
    DB::listen(function ($query) use (&$ddl): void {
        if (preg_match('/^(CREATE|DROP) INDEX/i', $query->sql) === 1) {
            $ddl[] = $query->sql;
        }
    });

    $this->indexes->sync($collection);

    // Every name PostgreSQL stored is the name computed: lower case, at most 63 bytes, and
    // distinct per field, so nothing is churned.
    expect($ddl)->toBe([])
        ->and(fisIndexes(7002))->toHaveCount(6);
});
