<?php

use App\Models\User;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

test('super admin can list all apps including ones they do not own', function () {
    $superAdmin = User::factory()->superAdmin()->create();
    $otherUser = User::factory()->create();

    App::factory()->count(3)->create(['owner_id' => $otherUser->id]);

    $response = $this->actingAs($superAdmin, 'sanctum')
        ->getJson('/api/apps');

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonCount(3, 'data');
});

test('super admin can create an app', function () {
    $superAdmin = User::factory()->superAdmin()->create();

    $response = $this->actingAs($superAdmin, 'sanctum')
        ->postJson('/api/apps', ['name' => 'Admin App']);

    $response->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.name', 'Admin App');
});

test('super admin can view any app', function () {
    $superAdmin = User::factory()->superAdmin()->create();
    $otherUser = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $otherUser->id]);

    $response = $this->actingAs($superAdmin, 'sanctum')
        ->getJson("/api/apps/{$app->id}");

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.name', $app->name);
});

test('super admin can update any app', function () {
    $superAdmin = User::factory()->superAdmin()->create();
    $otherUser = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $otherUser->id]);

    $response = $this->actingAs($superAdmin, 'sanctum')
        ->putJson("/api/apps/{$app->id}", ['name' => 'Renamed']);

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.name', 'Renamed');
});

test('super admin can delete any app', function () {
    $superAdmin = User::factory()->superAdmin()->create();
    $otherUser = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $otherUser->id]);

    $response = $this->actingAs($superAdmin, 'sanctum')
        ->deleteJson("/api/apps/{$app->id}");

    $response->assertOk()
        ->assertJsonPath('success', true);
    $this->assertSoftDeleted('apps', ['id' => $app->id]);
});

test('super admin can manage collections on any app', function () {
    $superAdmin = User::factory()->superAdmin()->create();
    $otherUser = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $otherUser->id]);

    $response = $this->actingAs($superAdmin, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections", [
            'name' => 'Items',
            'schema' => ['title' => 'string'],
        ]);

    $response->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.name', 'Items');
});

test('super admin can CRUD records on any app collection', function () {
    $superAdmin = User::factory()->superAdmin()->create();
    $otherUser = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $otherUser->id]);
    $collection = Collection::factory()->create(['app_id' => $app->id]);

    $response = $this->actingAs($superAdmin, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections/{$collection->id}/records", [
            'data' => ['title' => 'Super Admin Record'],
        ]);

    $response->assertCreated();
    $recordId = $response->json('data.id');

    $response = $this->actingAs($superAdmin, 'sanctum')
        ->putJson("/api/apps/{$app->id}/collections/{$collection->id}/records/{$recordId}", [
            'data' => ['title' => 'Updated by Super Admin'],
        ]);

    $response->assertOk()
        ->assertJsonPath('data.data.title', 'Updated by Super Admin');

    $response = $this->actingAs($superAdmin, 'sanctum')
        ->deleteJson("/api/apps/{$app->id}/collections/{$collection->id}/records/{$recordId}");

    $response->assertOk()
        ->assertJsonPath('success', true);
});

test('super admin bypasses record ACL read restrictions', function () {
    $superAdmin = User::factory()->superAdmin()->create();
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $collection = Collection::factory()->create(['app_id' => $app->id]);

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['secret' => 'data'],
        'acl' => [
            'read' => ['users' => [$owner->id]],
            'write' => ['users' => [$owner->id]],
        ],
    ]);

    $response = $this->actingAs($superAdmin, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records/{$record->id}");

    $response->assertOk()
        ->assertJsonPath('data.data.secret', 'data');
});

test('super admin bypasses record ACL write restrictions', function () {
    $superAdmin = User::factory()->superAdmin()->create();
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $collection = Collection::factory()->create(['app_id' => $app->id]);

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'Original'],
        'acl' => [
            'write' => ['users' => [$owner->id]],
        ],
    ]);

    $response = $this->actingAs($superAdmin, 'sanctum')
        ->putJson("/api/apps/{$app->id}/collections/{$collection->id}/records/{$record->id}", [
            'data' => ['title' => 'Modified by super admin'],
        ]);

    $response->assertOk()
        ->assertJsonPath('data.data.title', 'Modified by super admin');
});

test('regular user cannot see apps they do not own or belong to', function () {
    $regularUser = User::factory()->create();
    $otherUser = User::factory()->create();

    App::factory()->count(3)->create(['owner_id' => $otherUser->id]);

    $response = $this->actingAs($regularUser, 'sanctum')
        ->getJson('/api/apps');

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonCount(0, 'data');
});

test('is_super_admin defaults to false for new users', function () {
    $user = User::factory()->create();
    $user->refresh();

    expect($user->isSuperAdmin())->toBeFalse();
    expect($user->is_super_admin)->toBeFalse();
});

test('super admin factory state works correctly', function () {
    $user = User::factory()->superAdmin()->create();

    expect($user->isSuperAdmin())->toBeTrue();
    expect($user->is_super_admin)->toBeTrue();
});
