<?php

use App\Models\User;
use Modules\Apps\app\Models\App;

test('authenticated user can list their apps', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    // Create another app that doesn't belong to this user
    App::factory()->create();

    $response = $this->actingAs($user, 'sanctum')
        ->getJson('/api/apps');

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', $app->name)
        ->assertJsonStructure(['success', 'data', 'meta' => ['total', 'limit', 'skip']]);
});

test('unauthenticated user cannot list apps', function () {
    $response = $this->getJson('/api/apps');

    $response->assertUnauthorized()
        ->assertJsonPath('success', false);
});

test('authenticated user can create an app', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')
        ->postJson('/api/apps', [
            'name' => 'My Test App',
            'description' => 'A test application',
        ]);

    $response->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.name', 'My Test App')
        ->assertJsonPath('data.slug', 'my-test-app');

    $this->assertDatabaseHas('apps', [
        'name' => 'My Test App',
        'owner_id' => $user->id,
    ]);

    // Owner should be added as admin member
    $this->assertDatabaseHas('app_user', [
        'app_id' => $response->json('data.id'),
        'user_id' => $user->id,
        'role' => 'admin',
    ]);
});

test('bearer token request can create an app', function () {
    $user = User::factory()->create();
    $token = $user->createToken('staging-rehearsal')->plainTextToken;

    $response = $this
        ->withHeader('Authorization', 'Bearer '.$token)
        ->postJson('/api/apps', [
            'name' => 'Bearer Token App',
            'description' => 'Created with a real bearer token',
        ]);

    $response->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.name', 'Bearer Token App');

    $this->assertDatabaseHas('apps', [
        'name' => 'Bearer Token App',
        'owner_id' => $user->id,
    ]);
});

test('app create page includes Social Network template', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->get('/apps/create');

    $response->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('apps/create')
            ->has('templates', 5)
            ->where('templates', fn ($templates) => collect($templates)->contains('id', 'social'))
        );
});

test('app creation requires a name', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')
        ->postJson('/api/apps', []);

    $response->assertUnprocessable()
        ->assertJsonPath('success', false)
        ->assertJsonValidationErrors(['name']);
});

test('app creation with a duplicate generated slug returns a validation error', function () {
    $user = User::factory()->create();

    App::factory()->create([
        'owner_id' => $user->id,
        'name' => 'Staging Rehearsal App',
        'slug' => 'staging-rehearsal-app',
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson('/api/apps', [
            'name' => 'Staging Rehearsal App',
            'description' => 'A duplicate rehearsal app',
        ]);

    $response->assertUnprocessable()
        ->assertJsonPath('success', false)
        ->assertJsonValidationErrors(['name']);
});

test('owner can view their app', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}");

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.name', $app->name);
});

test('non-member cannot view an app', function () {
    $user = User::factory()->create();
    $app = App::factory()->create();

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}");

    $response->assertForbidden()
        ->assertJsonPath('success', false);
});

test('member can view an app they belong to', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($member->id, ['role' => 'viewer']);

    $response = $this->actingAs($member, 'sanctum')
        ->getJson("/api/apps/{$app->id}");

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.name', $app->name);
});

test('owner can update their app', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->putJson("/api/apps/{$app->id}", [
            'name' => 'Updated App Name',
        ]);

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.name', 'Updated App Name');
});

test('non-owner non-admin cannot update an app', function () {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($viewer->id, ['role' => 'viewer']);

    $response = $this->actingAs($viewer, 'sanctum')
        ->putJson("/api/apps/{$app->id}", [
            'name' => 'Hacked Name',
        ]);

    $response->assertForbidden();
});

test('owner can delete their app', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->deleteJson("/api/apps/{$app->id}");

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'App deleted successfully.');

    $this->assertSoftDeleted('apps', ['id' => $app->id]);
});

test('non-owner cannot delete an app', function () {
    $owner = User::factory()->create();
    $admin = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($admin->id, ['role' => 'admin']);

    $response = $this->actingAs($admin, 'sanctum')
        ->deleteJson("/api/apps/{$app->id}");

    $response->assertForbidden();
});

test('app list supports pagination with limit and offset', function () {
    $user = User::factory()->create();
    App::factory()->count(5)->create(['owner_id' => $user->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson('/api/apps?limit=2&skip=1');

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.total', 5)
        ->assertJsonPath('meta.limit', 2)
        ->assertJsonPath('meta.skip', 1);
});
