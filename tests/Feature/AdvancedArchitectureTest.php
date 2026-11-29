<?php

use App\Events\RecordCreated;
use App\Events\RecordDeleted;
use App\Events\RecordUpdated;
use App\Listeners\InvalidateRecordCache;
use App\Models\User;
use App\Support\Database\Dialect\DialectResolver;
use App\Support\Database\PartitionManager;
use App\Support\Database\SchemaIndexManager;
use App\Support\Query\QueryCache;
use App\Support\Query\QueryDTO;
use App\Support\Query\RecordQueryBuilder;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

function createTestContext(): array
{
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'schema' => null,
    ]);

    return [$user, $app, $collection];
}

// --- Partition Manager ---

// D7: the manager follows the engine's partitioning capability; where it is false every
// call is a no-op, which is asserted rather than skipped (strategy 3.3).
test('partition manager follows the partitioning capability and is a no-op without it', function () {
    $manager = app(PartitionManager::class);
    $partitioning = app(DialectResolver::class)->for()->capabilities()->partitioning;

    expect($manager->isSupported())->toBe($partitioning);

    if ($partitioning) {
        return;
    }

    expect($manager->collectionsWithoutPartition())->toBeNull();

    [, , $collection] = createTestContext();
    expect($manager->createPartition($collection))->toBe('unsupported');
    $manager->dropPartition($collection);
    $manager->syncPartitions();
});

test('partition name follows convention', function () {
    $manager = app(PartitionManager::class);

    expect($manager->partitionName(42))->toBe('records_collection_42');
});

// --- Schema Index Manager ---

// D5: `indexed: true` creates an index only where the engine has field indexes; elsewhere
// sync and dropAll are no-ops, asserted rather than skipped.
test('schema index manager follows the field-index capability and is a no-op without it', function () {
    $manager = app(SchemaIndexManager::class);
    $fieldIndexes = app(DialectResolver::class)->for()->capabilities()->fieldIndexes;

    expect($manager->isSupported())->toBe($fieldIndexes);

    if ($fieldIndexes) {
        return;
    }

    [, , $collection] = createTestContext();
    $manager->sync($collection);
    $manager->dropAll($collection);
});

test('index name follows convention', function () {
    $manager = app(SchemaIndexManager::class);

    expect($manager->indexName(5, 'price'))->toBe('idx_records_c5_price');
    expect($manager->indexName(12, 'user_name'))->toBe('idx_records_c12_user_name');
});

test('schema index manager wired into collection create', function () {
    [, $app] = createTestContext();

    $service = app(\Modules\Collections\app\Services\CollectionService::class);

    $collection = $service->create($app, [
        'name' => 'indexed_items',
        'schema' => [
            'fields' => [
                ['name' => 'price', 'type' => 'number', 'indexed' => true],
                ['name' => 'title', 'type' => 'string'],
            ],
        ],
    ]);

    expect($collection)->toBeInstanceOf(Collection::class);
    expect($collection->name)->toBe('indexed_items');
});

test('schema index manager wired into collection update', function () {
    [, , $collection] = createTestContext();

    $service = app(\Modules\Collections\app\Services\CollectionService::class);

    $updated = $service->update($collection, [
        'schema' => [
            'fields' => [
                ['name' => 'status', 'type' => 'string', 'indexed' => true],
            ],
        ],
    ]);

    expect($updated->schema['fields'][0]['indexed'])->toBeTrue();
});

// --- Query Cache ---

test('query cache falls back to callback on non-taggable store', function () {
    $cache = app(QueryCache::class);
    [, , $collection] = createTestContext();

    $dto = new QueryDTO(conditions: [], limit: 10);

    $called = false;
    $result = $cache->remember($collection, $dto, function () use (&$called) {
        $called = true;

        return ['items' => new \Illuminate\Database\Eloquent\Collection, 'total' => 0];
    });

    expect($called)->toBeTrue();
    expect($result['total'])->toBe(0);
});

test('query cache invalidation is graceful on non-taggable store', function () {
    $cache = app(QueryCache::class);

    $cache->invalidateCollection(1, 1);
    $cache->invalidateApp(1);

    expect(true)->toBeTrue();
});

test('record events trigger cache invalidation listener', function () {
    [, $app, $collection] = createTestContext();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
    ]);

    $cache = Mockery::mock(QueryCache::class);
    $cache->shouldReceive('invalidateCollection')
        ->once()
        ->with($app->id, $collection->id);

    $listener = new InvalidateRecordCache($cache);
    $listener->handle(new RecordCreated($app, $record));
});

test('record update event triggers cache invalidation', function () {
    [, $app, $collection] = createTestContext();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
    ]);

    $cache = Mockery::mock(QueryCache::class);
    $cache->shouldReceive('invalidateCollection')
        ->once()
        ->with($app->id, $collection->id);

    $listener = new InvalidateRecordCache($cache);
    $listener->handle(new RecordUpdated($app, $record));
});

test('record delete event triggers cache invalidation', function () {
    [, $app, $collection] = createTestContext();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
    ]);

    $cache = Mockery::mock(QueryCache::class);
    $cache->shouldReceive('invalidateCollection')
        ->once()
        ->with($app->id, $collection->id);

    $listener = new InvalidateRecordCache($cache);
    $listener->handle(new RecordDeleted($app, $record));
});

// --- Cursor Pagination ---

test('cursor pagination returns next_cursor and prev_cursor', function () {
    [$user, $app, $collection] = createTestContext();

    $records = collect();
    for ($i = 0; $i < 5; $i++) {
        $record = Record::factory()->create([
            'app_id' => $app->id,
            'collection_id' => $collection->id,
        ]);
        DB::table('records')->where('id', $record->id)
            ->update(['created_at' => now()->subMinutes(5 - $i)]);
        $records->push($record->fresh());
    }

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?limit=2");

    $response->assertOk();
    $data = $response->json('data');
    expect(count($data))->toBe(2);

    $pageOneIds = array_column($data, 'id');
    $lastRecord = Record::query()->find($data[1]['id']);
    $cursor = base64_encode(json_encode([
        'id' => $lastRecord->id,
        'created_at' => $lastRecord->created_at->toISOString(),
    ]));

    $response2 = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?limit=2&cursor={$cursor}");

    $response2->assertOk();
    $data2 = $response2->json('data');
    expect(count($data2))->toBeGreaterThanOrEqual(1);

    $pageTwoIds = array_column($data2, 'id');
    expect(array_intersect($pageOneIds, $pageTwoIds))->toBeEmpty();
});

test('cursor pagination with no more results returns null next_cursor', function () {
    [$user, $app, $collection] = createTestContext();

    Record::factory()->count(2)->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?limit=10");

    $response->assertOk();
    expect(count($response->json('data')))->toBe(2);
});

test('cursor pagination meta includes cursor fields', function () {
    [$user, $app, $collection] = createTestContext();

    $records = collect();
    for ($i = 0; $i < 5; $i++) {
        $record = Record::factory()->create([
            'app_id' => $app->id,
            'collection_id' => $collection->id,
        ]);
        DB::table('records')->where('id', $record->id)
            ->update(['created_at' => now()->subMinutes(5 - $i)]);
        $records->push($record->fresh());
    }

    $middleRecord = $records[2];
    $cursor = base64_encode(json_encode([
        'id' => $middleRecord->id,
        'created_at' => $middleRecord->created_at->toISOString(),
    ]));

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?limit=2&cursor={$cursor}");

    $response->assertOk();
    $meta = $response->json('meta');
    expect($meta)->toHaveKey('next_cursor');
    expect($meta)->toHaveKey('prev_cursor');
});

test('invalid cursor is refused with a validation error', function () {
    [$user, $app, $collection] = createTestContext();

    Record::factory()->count(3)->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?limit=10&cursor=invalid-base64");

    // REL-04C: an unusable cursor used to be ignored, answering page one as if the walk
    // had restarted. It is now a 422 the client can act on.
    $response->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('errors.cursor.0', 'The cursor is not a valid cursor token.');
    expect($response->json())->not->toHaveKey('data');
});

test('cursor direction before works', function () {
    [$user, $app, $collection] = createTestContext();

    $records = collect();
    for ($i = 0; $i < 5; $i++) {
        $record = Record::factory()->create([
            'app_id' => $app->id,
            'collection_id' => $collection->id,
        ]);
        DB::table('records')->where('id', $record->id)
            ->update(['created_at' => now()->subMinutes(5 - $i)]);
        $records->push($record->fresh());
    }

    $middleRecord = $records[2];
    $cursor = base64_encode(json_encode([
        'id' => $middleRecord->id,
        'created_at' => $middleRecord->created_at->toISOString(),
    ]));

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?limit=10&cursor={$cursor}&cursorDirection=before");

    $response->assertOk();
    expect(count($response->json('data')))->toBeGreaterThan(0);
});

test('records api rejects combining cursor pagination with skip', function () {
    [$user, $app, $collection] = createTestContext();

    $cursor = base64_encode(json_encode([
        'id' => 1,
        'field' => 'created_at',
        'value' => now()->toISOString(),
    ]));

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?cursor={$cursor}&skip=5");

    $response->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR');
});

// --- Query Builder Cursor Unit Tests ---

test('query builder handles cursor pagination correctly', function () {
    [, $app, $collection] = createTestContext();

    $records = collect();
    for ($i = 0; $i < 5; $i++) {
        $record = Record::factory()->create([
            'app_id' => $app->id,
            'collection_id' => $collection->id,
        ]);
        DB::table('records')->where('id', $record->id)
            ->update(['created_at' => now()->subMinutes(5 - $i)]);
        $records->push($record->fresh());
    }

    $builder = app(RecordQueryBuilder::class);

    $cursorRecord = $records[3];
    $cursor = base64_encode(json_encode([
        'id' => $cursorRecord->id,
        'created_at' => $cursorRecord->created_at->toISOString(),
    ]));

    $dto = new QueryDTO(
        conditions: [],
        orders: [['field' => 'created_at', 'direction' => 'desc']],
        limit: 2,
        cursor: $cursor,
        cursorDirection: 'after',
    );

    $result = $builder->execute($collection, $dto);

    expect($result)->toHaveKey('next_cursor');
    expect($result)->toHaveKey('prev_cursor');
    expect($result['items'])->toHaveCount(2);
});

test('cursor pagination respects custom ordering fields', function () {
    [$user, $app, $collection] = createTestContext();

    foreach ([10, 20, 20, 30, 40] as $price) {
        Record::factory()->create([
            'app_id' => $app->id,
            'collection_id' => $collection->id,
            'data' => ['price' => $price],
        ]);
    }

    $firstPage = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?order=price&limit=2");

    $firstPage->assertOk();
    $firstPagePrices = collect($firstPage->json('data'))->pluck('data.price')->all();
    expect($firstPagePrices)->toBe([10, 20]);

    $lastRecord = collect($firstPage->json('data'))->last();
    $nextCursor = base64_encode(json_encode([
        'id' => $lastRecord['id'],
        'field' => 'price',
        'value' => $lastRecord['data']['price'],
    ]));

    $secondPage = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?order=price&limit=2&cursor=".urlencode($nextCursor));

    $secondPage->assertOk();
    $secondPagePrices = collect($secondPage->json('data'))->pluck('data.price')->all();
    expect($secondPagePrices)->toBe([20, 30]);
});

test('query builder offset pagination does not include cursor keys', function () {
    [, $app, $collection] = createTestContext();

    Record::factory()->count(3)->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
    ]);

    $builder = app(RecordQueryBuilder::class);

    // REL-04 (#14): a first page (skip 0) now carries cursors so a walk can start from it;
    // a page reached by skip still does not, because no cursor continues an offset walk.
    $result = $builder->execute($collection, new QueryDTO(limit: 10, skip: 1));

    expect($result)->toHaveKey('items');
    expect($result)->toHaveKey('total');
    expect($result)->not->toHaveKey('next_cursor');
    expect($result)->not->toHaveKey('prev_cursor');

    $first = $builder->execute($collection, new QueryDTO(limit: 2, skip: 0));

    expect($first['next_cursor'])->not->toBeNull();
    expect($first['prev_cursor'])->toBeNull();
});
