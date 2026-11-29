<?php

use App\Events\CollectionCreated;
use App\Models\User;
use App\Support\Database\Dialect\DialectResolver;
use App\Support\Database\PartitionManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/*
|--------------------------------------------------------------------------
| Per-collection partitions of `records` (PostgreSQL; D7 elsewhere)
|--------------------------------------------------------------------------
|
| PartitionManager bound the collection id as a DDL parameter, which PostgreSQL refuses
| (42P18 "could not determine data type of parameter $1"), so no collection ever got its
| partition and the failure was only a warning. Records kept working from records_default.
|
| On an engine without the partitioning capability (the MySQL family, D7) each test asserts
| the documented difference instead of skipping (strategy 3.3): the manager answers
| 'unsupported', records live in `records` and stay readable, nothing is logged as an
| error, and deployment-check reports INFO.
|
*/

function cpPartitioned(): bool
{
    return app(DialectResolver::class)->for()->capabilities()->partitioning;
}

function cpCollection(): Collection
{
    $app = App::factory()->create(['owner_id' => User::factory()->create()->id]);

    return Collection::factory()->create(['app_id' => $app->id]);
}

/** @return list<string> */
function cpPartitions(): array
{
    return collect(DB::select(
        "SELECT c.relname FROM pg_class c JOIN pg_inherits i ON i.inhrelid = c.oid WHERE i.inhparent = 'records'::regclass"
    ))->pluck('relname')->all();
}

function cpDeploymentCheck(): array
{
    Artisan::call('mozia:deployment-check', ['--json' => true]);
    $raw = Artisan::output();
    $checks = json_decode(substr($raw, 0, strpos($raw, "\n]") + 2), true);

    return array_column($checks, null, 'capability')['partitions'];
}

it('creates the partition when a collection is created, and its records land in it', function (): void {
    $collection = cpCollection();

    // The queued listener runs synchronously here, as with QUEUE_CONNECTION=sync.
    event(new CollectionCreated($collection->app, $collection));

    if (! cpPartitioned()) {
        Record::factory()->create(['app_id' => $collection->app_id, 'collection_id' => $collection->id, 'data' => ['n' => 1]]);

        expect(app(PartitionManager::class)->createPartition($collection))->toBe('unsupported')
            ->and(Record::query()->where('collection_id', $collection->id)->count())->toBe(1);

        return;
    }

    expect(cpPartitions())->toContain("records_collection_{$collection->id}");

    Record::factory()->create(['app_id' => $collection->app_id, 'collection_id' => $collection->id, 'data' => ['n' => 1]]);

    expect(DB::table("records_collection_{$collection->id}")->count())->toBe(1)
        ->and(DB::table('records_default')->where('collection_id', $collection->id)->count())->toBe(0)
        ->and(Record::query()->where('collection_id', $collection->id)->count())->toBe(1)
        ->and(app(PartitionManager::class)->createPartition($collection))->toBe('exists');
});

it('skips a collection whose records already sit in records_default and keeps them', function (): void {
    $collection = cpCollection();
    Record::factory()->create(['app_id' => $collection->app_id, 'collection_id' => $collection->id, 'data' => ['n' => 1]]);
    Log::spy();

    if (! cpPartitioned()) {
        expect(app(PartitionManager::class)->createPartition($collection))->toBe('unsupported')
            ->and(Record::query()->where('collection_id', $collection->id)->count())->toBe(1);
        Log::shouldNotHaveReceived('error');

        return;
    }

    expect(app(PartitionManager::class)->createPartition($collection))->toBe('skipped')
        ->and(cpPartitions())->not->toContain("records_collection_{$collection->id}")
        ->and(Record::query()->where('collection_id', $collection->id)->count())->toBe(1);

    Log::shouldHaveReceived('error')->withArgs(fn (string $message): bool => str_contains($message, 'already in records_default'))->once();
});

it('reports a failed DDL as failed, logs it, and leaves the caller\'s transaction usable', function (): void {
    $collection = cpCollection();

    if (! cpPartitioned()) {
        // No partition DDL is ever issued, so there is nothing to fail.
        Log::spy();

        expect(app(PartitionManager::class)->createPartition($collection))->toBe('unsupported')
            ->and(DB::table('collections')->where('id', $collection->id)->exists())->toBeTrue();
        Log::shouldNotHaveReceived('error');

        return;
    }

    // Another partition already covers this collection id, so CREATE ... FOR VALUES IN fails.
    DB::statement("CREATE TABLE cp_overlap_{$collection->id} PARTITION OF records FOR VALUES IN ({$collection->id})");
    Log::spy();

    expect(app(PartitionManager::class)->createPartition($collection))->toBe('failed')
        ->and(DB::table('collections')->where('id', $collection->id)->exists())->toBeTrue();

    Log::shouldHaveReceived('error')->withArgs(fn (string $message): bool => str_starts_with($message, "Failed to create partition records_collection_{$collection->id}"))->once();
});

it('names the collections without a partition in the deployment check', function (): void {
    if (! cpPartitioned()) {
        cpCollection();

        expect(app(PartitionManager::class)->collectionsWithoutPartition())->toBeNull()
            ->and(cpDeploymentCheck()['state'])->toBe('INFO')
            ->and(cpDeploymentCheck()['detail'])->toContain('not partitioned');

        return;
    }

    expect(cpDeploymentCheck()['state'])->toBe('OK');

    $collection = cpCollection();

    expect(app(PartitionManager::class)->collectionsWithoutPartition())->toBe(1)
        ->and(cpDeploymentCheck()['state'])->toBe('WARN')
        ->and(cpDeploymentCheck()['detail'])->toContain('1 collection(s) have no partition of their own');

    app(PartitionManager::class)->createPartition($collection);

    expect(app(PartitionManager::class)->collectionsWithoutPartition())->toBe(0)
        ->and(cpDeploymentCheck()['state'])->toBe('OK');
});
