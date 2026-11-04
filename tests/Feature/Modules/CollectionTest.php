<?php

use App\Models\User;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;

test('app owner can list collections', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    Collection::factory()->count(3)->create(['app_id' => $app->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections");

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonCount(3, 'data')
        ->assertJsonStructure(['success', 'data', 'meta' => ['total', 'limit', 'skip']]);
});

test('non-member cannot list collections', function () {
    $user = User::factory()->create();
    $app = App::factory()->create();

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections");

    $response->assertForbidden()
        ->assertJsonPath('success', false);
});

test('app owner can create a collection', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections", [
            'name' => 'Posts',
            'schema' => [
                'fields' => [
                    ['name' => 'title', 'type' => 'string', 'required' => true],
                    ['name' => 'body', 'type' => 'text', 'required' => false],
                ],
            ],
        ]);

    $response->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.name', 'Posts');

    $this->assertDatabaseHas('collections', [
        'app_id' => $app->id,
        'name' => 'Posts',
    ]);
});

test('bearer token request can create a collection for an app the user belongs to', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $token = $user->createToken('staging-rehearsal')->plainTextToken;

    $response = $this
        ->withHeader('Authorization', 'Bearer '.$token)
        ->postJson("/api/apps/{$app->id}/collections", [
            'name' => 'Orders',
            'schema' => [
                'fields' => [
                    ['name' => 'status', 'type' => 'string', 'required' => true],
                    ['name' => 'total', 'type' => 'number', 'required' => true],
                ],
            ],
        ]);

    $response->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.name', 'Orders');

    $this->assertDatabaseHas('collections', [
        'app_id' => $app->id,
        'name' => 'Orders',
    ]);
});

test('collection creation requires a name', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections", []);

    $response->assertUnprocessable()
        ->assertJsonPath('success', false)
        ->assertJsonValidationErrors(['name']);
});

test('collection creation accepts relation schema fields that target another collection in the same app', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'customers',
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections", [
            'name' => 'orders',
            'schema' => [
                'fields' => [
                    [
                        'name' => 'customer',
                        'type' => 'relation',
                        'target_collection' => 'customers',
                        'mode' => 'one',
                        'on_delete' => 'restrict',
                        'required' => true,
                        'indexed' => true,
                    ],
                ],
            ],
        ]);

    $response->assertCreated()
        ->assertJsonPath('data.schema.fields.0.type', 'relation')
        ->assertJsonPath('data.schema.fields.0.target_collection', 'customers')
        ->assertJsonPath('data.schema.fields.0.mode', 'one');
});

test('collection creation rejects relation schema fields that target missing collections', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections", [
            'name' => 'orders',
            'schema' => [
                'fields' => [
                    [
                        'name' => 'customer',
                        'type' => 'relation',
                        'target_collection' => 'customers',
                        'mode' => 'one',
                    ],
                ],
            ],
        ]);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['schema.fields.0.target_collection']);
});

test('collection creation accepts app_users as a built-in relation target', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections", [
            'name' => 'orders',
            'schema' => [
                'fields' => [
                    [
                        'name' => 'owner',
                        'type' => 'relation',
                        'target_collection' => 'app_users',
                        'mode' => 'one',
                    ],
                ],
            ],
        ]);

    $response->assertCreated()
        ->assertJsonPath('data.schema.fields.0.target_collection', 'app_users');
});

test('viewer cannot create a collection', function () {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($viewer->id, ['role' => 'viewer']);

    $response = $this->actingAs($viewer, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections", [
            'name' => 'Posts',
        ]);

    $response->assertForbidden();
});

test('app owner can view a collection', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create(['app_id' => $app->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}");

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.name', $collection->name);
});

test('app owner can update a collection', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create(['app_id' => $app->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->putJson("/api/apps/{$app->id}/collections/{$collection->id}", [
            'name' => 'Updated Posts',
        ]);

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.name', 'Updated Posts');
});

test('app owner can delete a collection', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create(['app_id' => $app->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->deleteJson("/api/apps/{$app->id}/collections/{$collection->id}");

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Collection deleted successfully.');

    $this->assertDatabaseMissing('collections', ['id' => $collection->id]);
});

test('collection list supports pagination', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    Collection::factory()->count(5)->create(['app_id' => $app->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections?limit=2&skip=0");

    $response->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.total', 5)
        ->assertJsonPath('meta.limit', 2)
        ->assertJsonPath('meta.skip', 0);
});

test('collections index page includes relation target collection options', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    Collection::factory()->create(['app_id' => $app->id, 'name' => 'orders']);
    Collection::factory()->create(['app_id' => $app->id, 'name' => 'customers']);

    $response = $this->actingAs($user)
        ->get("/apps/{$app->id}/collections");

    $response->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('apps/collections/index')
            ->where('relationTargetCollections', ['app_users', 'customers', 'orders'])
        );
});

test('collection show page includes relation target collection options including the current collection', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    Collection::factory()->create(['app_id' => $app->id, 'name' => 'customers']);
    $orders = Collection::factory()->create(['app_id' => $app->id, 'name' => 'orders']);

    $response = $this->actingAs($user)
        ->get("/apps/{$app->id}/collections/{$orders->id}");

    $response->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('apps/collections/show')
            ->where('relationTargetCollections', ['app_users', 'customers', 'orders'])
        );
});
