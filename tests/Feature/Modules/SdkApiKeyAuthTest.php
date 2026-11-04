<?php

use App\Enums\AppKeyType;
use App\Models\User;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/*
|--------------------------------------------------------------------------
| SDK API Key Authentication Tests
|--------------------------------------------------------------------------
|
| Tests for authenticating via X-Mozia-Api-Key header,
| verifying key scoping, type restrictions, and dual auth support.
| Uses the unified app_keys table (AppKey model).
|
*/

test('can authenticate with api key to list collections', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    Collection::factory()->count(2)->create(['app_id' => $app->id]);

    $appKey = AppKey::factory()->ofType(AppKeyType::Read)->create([
        'app_id' => $app->id,
    ]);

    $response = $this->getJson("/api/apps/{$app->id}/collections", [
        'X-Mozia-Api-Key' => $appKey->key_value,
    ]);

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonCount(2, 'data');
});

test('can authenticate with api key to list records', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create(['app_id' => $app->id]);
    Record::factory()->count(3)->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
    ]);

    $appKey = AppKey::factory()->ofType(AppKeyType::Read)->create([
        'app_id' => $app->id,
    ]);

    $response = $this->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records", [
        'X-Mozia-Api-Key' => $appKey->key_value,
    ]);

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonCount(3, 'data');
});

test('read-only api key cannot create a record', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create(['app_id' => $app->id]);

    $appKey = AppKey::factory()->ofType(AppKeyType::Read)->create([
        'app_id' => $app->id,
    ]);

    $response = $this->postJson("/api/apps/{$app->id}/collections/{$collection->id}/records", [
        'data' => ['title' => 'Test'],
    ], [
        'X-Mozia-Api-Key' => $appKey->key_value,
    ]);

    $response->assertForbidden()
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', 'This API key only has read access.');
});

test('write api key can create a record', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create(['app_id' => $app->id]);

    $appKey = AppKey::factory()->ofType(AppKeyType::Write)->create([
        'app_id' => $app->id,
    ]);

    $response = $this->postJson("/api/apps/{$app->id}/collections/{$collection->id}/records", [
        'data' => ['title' => 'SDK Created'],
    ], [
        'X-Mozia-Api-Key' => $appKey->key_value,
    ]);

    $response->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.data.title', 'SDK Created');
});

test('admin api key can manage app keys', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $adminKey = AppKey::factory()->ofType(AppKeyType::Admin)->create([
        'app_id' => $app->id,
    ]);

    $response = $this->postJson("/api/apps/{$app->id}/keys", [
        'key_type' => AppKeyType::Read->value,
    ], [
        'X-Mozia-Api-Key' => $adminKey->key_value,
    ]);

    $response->assertCreated()
        ->assertJsonPath('success', true);
});

test('invalid api key returns 401', function () {
    $app = App::factory()->create();

    $response = $this->getJson("/api/apps/{$app->id}/collections", [
        'X-Mozia-Api-Key' => 'invalid-key-that-does-not-exist',
    ]);

    $response->assertUnauthorized()
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', 'Invalid or expired app key.');
});

test('expired api key returns 401', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $appKey = AppKey::factory()->ofType(AppKeyType::Read)->create([
        'app_id' => $app->id,
        'expires_at' => now()->subDay(),
    ]);

    $response = $this->getJson("/api/apps/{$app->id}/collections", [
        'X-Mozia-Api-Key' => $appKey->key_value,
    ]);

    $response->assertUnauthorized()
        ->assertJsonPath('success', false);
});

test('api key scoped to wrong app returns 403', function () {
    $user = User::factory()->create();
    $app1 = App::factory()->create(['owner_id' => $user->id]);
    $app2 = App::factory()->create(['owner_id' => $user->id]);

    $appKey = AppKey::factory()->ofType(AppKeyType::Read)->create([
        'app_id' => $app1->id,
    ]);

    $response = $this->getJson("/api/apps/{$app2->id}/collections", [
        'X-Mozia-Api-Key' => $appKey->key_value,
    ]);

    $response->assertForbidden()
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', 'API key does not belong to this application.');
});

test('sanctum token and api key both work as auth methods', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    Collection::factory()->create(['app_id' => $app->id]);

    $sanctumResponse = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections");
    $sanctumResponse->assertOk();

    $appKey = AppKey::factory()->ofType(AppKeyType::Read)->create([
        'app_id' => $app->id,
    ]);

    $apiKeyResponse = $this->getJson("/api/apps/{$app->id}/collections", [
        'X-Mozia-Api-Key' => $appKey->key_value,
    ]);
    $apiKeyResponse->assertOk();
});

test('write api key can upload a file', function () {
    \Illuminate\Support\Facades\Storage::fake('local');

    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $appKey = AppKey::factory()->ofType(AppKeyType::Write)->create([
        'app_id' => $app->id,
    ]);

    $file = \Illuminate\Http\UploadedFile::fake()->create('test.pdf', 1024, 'application/pdf');

    $response = $this->postJson("/api/apps/{$app->id}/files", [
        'file' => $file,
    ], [
        'X-Mozia-Api-Key' => $appKey->key_value,
    ]);

    $response->assertCreated()
        ->assertJsonPath('success', true);
});

test('write api key can track analytics event', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $appKey = AppKey::factory()->ofType(AppKeyType::Write)->create([
        'app_id' => $app->id,
    ]);

    $response = $this->postJson("/api/apps/{$app->id}/analytics", [
        'event' => 'sdk_init',
        'payload' => ['sdk_version' => '1.0.0'],
    ], [
        'X-Mozia-Api-Key' => $appKey->key_value,
    ]);

    $response->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.event', 'sdk_init');
});

test('read api key can view analytics', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $appKey = AppKey::factory()->ofType(AppKeyType::Read)->create([
        'app_id' => $app->id,
    ]);

    \Modules\Analytics\app\Models\Analytic::factory()->count(2)->create(['app_id' => $app->id]);

    $response = $this->getJson("/api/apps/{$app->id}/analytics", [
        'X-Mozia-Api-Key' => $appKey->key_value,
    ]);

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonCount(2, 'data');
});

test('no auth at all returns 401', function () {
    $app = App::factory()->create();

    $response = $this->getJson("/api/apps/{$app->id}/collections");

    $response->assertUnauthorized()
        ->assertJsonPath('success', false);
});
