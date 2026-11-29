<?php

use App\Http\Controllers\Api\DevtoolsController;
use App\Models\User;
use App\Support\Database\Dialect\DialectResolver;
use App\Support\Database\Dialect\Engine;
use App\Support\Database\PartitionManager;
use App\Support\Database\SchemaIndexManager;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;

/*
| DB-18: the engine's capability differences (D5 field indexes, D7 partitioning) are
| reported, not hidden. These tests hold on every engine the suite runs on: the
| expectations are read from the dialect of the connection under test.
*/

function databaseCapabilitiesContext(): array
{
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);
    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'schema' => ['fields' => [['name' => 'title', 'type' => 'string', 'indexed' => true]]],
    ]);

    return [$owner, $app, $collection];
}

test('signed-in Dashboard pages are told the engine and its capabilities', function () {
    [$owner, $app, $collection] = databaseCapabilitiesContext();
    $dialect = app(DialectResolver::class)->for(DB::connection());

    $this->withoutVite()
        ->actingAs($owner)
        ->get("/apps/{$app->id}/collections/{$collection->id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('database.engine', $dialect->engine()->value)
            ->where('database.label', $dialect->engine()->label())
            ->where('database.capabilities', $dialect->capabilities()->toArray()));
});

test('guests are not told which database the server runs', function () {
    $this->withoutVite()
        ->get('/login')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('database', null));
});

test('field indexes and partitioning are PostgreSQL capabilities only (D5, D7)', function () {
    $dialect = app(DialectResolver::class)->for(DB::connection());
    $capabilities = $dialect->capabilities();
    $postgres = $dialect->engine() === Engine::Postgres;

    expect($capabilities->fieldIndexes)->toBe($postgres)
        ->and($capabilities->partitioning)->toBe($postgres)
        ->and(app(SchemaIndexManager::class)->isSupported())->toBe($capabilities->fieldIndexes)
        ->and(app(PartitionManager::class)->isSupported())->toBe($capabilities->partitioning);
});

test('the query explain response names the engine that produced the plan', function () {
    config()->set('mozia.devtools.enabled', true);
    [$owner, $app, $collection] = databaseCapabilitiesContext();

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/devtools/query/explain", ['collection_id' => $collection->id])
        ->assertOk()
        ->assertJsonPath('data.engine', app(DialectResolver::class)->for(DB::connection())->engine()->value);
});

test('index usage is read from MySQL-family plans as well as PostgreSQL plans', function (array $plan, string $index, float $cost, int $rows) {
    $controller = app(DevtoolsController::class);
    $analyze = new ReflectionMethod($controller, 'analyzeIndexUsage');

    expect($analyze->invoke($controller, $plan))->toBe(['index' => $index, 'cost' => $cost, 'rows' => $rows]);
})->with([
    'PostgreSQL index scan' => [
        [['QUERY PLAN' => 'Index Scan using idx_records_c5_title on records  (cost=0.15..8.17 rows=1 width=4)']],
        'idx_records_c5_title', 8.17, 1,
    ],
    'MySQL family, index' => [
        [['id' => 1, 'select_type' => 'SIMPLE', 'table' => 'records', 'type' => 'ref', 'key' => 'records_collection_id_index', 'rows' => 12, 'Extra' => 'Using where']],
        'records_collection_id_index', 0.0, 12,
    ],
    'MySQL family, full scan' => [
        [['id' => 1, 'select_type' => 'SIMPLE', 'table' => 'records', 'type' => 'ALL', 'key' => null, 'rows' => 40, 'Extra' => 'Using where']],
        'sequential_scan', 0.0, 40,
    ],
]);
