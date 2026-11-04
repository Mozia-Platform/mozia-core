<?php

use App\Models\CollectionMigration;
use App\Models\User;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;

test('creating collection with schema records initial migration', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $schema = [
        'fields' => [
            ['name' => 'title', 'type' => 'string', 'required' => true],
        ],
    ];

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections", [
            'name' => 'Posts',
            'schema' => $schema,
        ]);

    $response->assertCreated();

    $collection = Collection::query()->where('app_id', $app->id)->where('name', 'Posts')->first();
    expect($collection)->not->toBeNull();

    $migration = CollectionMigration::query()->where('collection_id', $collection->id)->first();
    expect($migration)->not->toBeNull()
        ->and($migration->version)->toBe(1)
        ->and($migration->schema_before)->toBeNull()
        ->and($migration->schema_after)->toBe($schema);
});

test('updating collection schema records migration', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $schema1 = [
        'fields' => [
            ['name' => 'title', 'type' => 'string', 'required' => true],
        ],
    ];
    $schema2 = [
        'fields' => [
            ['name' => 'title', 'type' => 'string', 'required' => true],
            ['name' => 'body', 'type' => 'string'],
        ],
    ];

    $createResponse = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections", [
            'name' => 'Posts',
            'schema' => $schema1,
        ]);
    $createResponse->assertCreated();

    $collection = Collection::query()->where('app_id', $app->id)->where('name', 'Posts')->first();

    $updateResponse = $this->actingAs($user, 'sanctum')
        ->putJson("/api/apps/{$app->id}/collections/{$collection->id}", [
            'schema' => $schema2,
            'migration_description' => 'Add body field',
        ]);
    $updateResponse->assertOk();

    $migrations = CollectionMigration::query()
        ->where('collection_id', $collection->id)
        ->orderBy('version')
        ->get();

    expect($migrations)->toHaveCount(2)
        ->and($migrations[1]->version)->toBe(2)
        ->and($migrations[1]->schema_before)->toBe($schema1)
        ->and($migrations[1]->schema_after)->toBe($schema2)
        ->and($migrations[1]->description)->toBe('Add body field');
});

test('can list schema migration history', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'Posts',
        'schema' => ['fields' => [['name' => 'title', 'type' => 'string']]],
    ]);

    CollectionMigration::query()->create([
        'collection_id' => $collection->id,
        'version' => 1,
        'schema_before' => null,
        'schema_after' => ['fields' => [['name' => 'title', 'type' => 'string']]],
        'description' => 'Initial schema',
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/migrations");

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.version', 1)
        ->assertJsonPath('data.0.description', 'Initial schema');
});

test('can rollback schema migration', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $schema1 = ['fields' => [['name' => 'title', 'type' => 'string']]];
    $schema2 = [
        'fields' => [
            ['name' => 'title', 'type' => 'string'],
            ['name' => 'body', 'type' => 'string'],
        ],
    ];

    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'Posts',
        'schema' => $schema2,
    ]);

    CollectionMigration::query()->create([
        'collection_id' => $collection->id,
        'version' => 1,
        'schema_before' => null,
        'schema_after' => $schema1,
        'description' => 'Initial',
    ]);
    CollectionMigration::query()->create([
        'collection_id' => $collection->id,
        'version' => 2,
        'schema_before' => $schema1,
        'schema_after' => $schema2,
        'description' => 'Add body',
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections/{$collection->id}/migrations/rollback");

    $response->assertOk()
        ->assertJsonPath('data.schema', $schema1);

    $collection->refresh();
    expect($collection->schema)->toBe($schema1);

    $migrationsCount = CollectionMigration::query()->where('collection_id', $collection->id)->count();
    expect($migrationsCount)->toBe(1);
});

test('rollback when no migrations returns 422', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'Posts',
        'schema' => null,
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections/{$collection->id}/migrations/rollback");

    $response->assertStatus(422)
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', 'No migration to rollback.');
});
