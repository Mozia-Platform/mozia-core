<?php

use App\Enums\AppKeyType;
use App\Models\User;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Repositories\RecordRepository;

/*
|--------------------------------------------------------------------------
| Phase 0 — Critical Security Fixes
|--------------------------------------------------------------------------
|
| Tests for: REST API ACL (PrincipalDTO), SQL injection prevention,
| cross-app access prevention (findForCollection).
|
*/

// ═══════════════════════════════════════════════════════════
// REST API ACL: Master Key
// ═══════════════════════════════════════════════════════════

test('master key sees all records including ACL-restricted', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create(['app_id' => $app->id]);

    $masterKey = AppKey::factory()->ofType(AppKeyType::MasterKey)->create([
        'app_id' => $app->id,
    ]);

    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'Public'],
    ]);
    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'Restricted'],
        'acl' => ['read' => ['users' => [999], 'public' => false]],
    ]);

    $response = $this->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records", [
        'X-Mozia-Api-Key' => $masterKey->key_value,
    ]);

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonCount(2, 'data');
});

// ═══════════════════════════════════════════════════════════
// REST API ACL: Non-Master API Key (public only)
// ═══════════════════════════════════════════════════════════

test('read api key sees only public records', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create(['app_id' => $app->id]);

    $readKey = AppKey::factory()->ofType(AppKeyType::Read)->create([
        'app_id' => $app->id,
    ]);

    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'Public'],
    ]);
    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'Restricted'],
        'acl' => ['read' => ['users' => [999], 'public' => false]],
    ]);

    $response = $this->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records", [
        'X-Mozia-Api-Key' => $readKey->key_value,
    ]);

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.data.title', 'Public');
});

// ═══════════════════════════════════════════════════════════
// SQL Injection Prevention
// ═══════════════════════════════════════════════════════════

test('invalid field name in where clause is rejected', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create(['app_id' => $app->id]);
    $readKey = AppKey::factory()->ofType(AppKeyType::Read)->create(['app_id' => $app->id]);

    $where = json_encode(["x' OR 1=1--" => ['$eq' => 1]]);
    $response = $this->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?where={$where}", [
        'X-Mozia-Api-Key' => $readKey->key_value,
    ]);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['field']);
});

test('invalid field name in order is rejected', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create(['app_id' => $app->id]);
    $readKey = AppKey::factory()->ofType(AppKeyType::Read)->create(['app_id' => $app->id]);

    $response = $this->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?order=-id;DROP%20TABLE%20records", [
        'X-Mozia-Api-Key' => $readKey->key_value,
    ]);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['field']);
});

test('valid nested field names are accepted', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create(['app_id' => $app->id]);
    $readKey = AppKey::factory()->ofType(AppKeyType::Read)->create(['app_id' => $app->id]);

    $where = json_encode(['address.city' => ['$eq' => 'NYC']]);
    $response = $this->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?where={$where}", [
        'X-Mozia-Api-Key' => $readKey->key_value,
    ]);

    $response->assertOk();
});

// ═══════════════════════════════════════════════════════════
// Cross-App Access: findForCollection
// ═══════════════════════════════════════════════════════════

test('findForCollection returns null for record in different collection', function () {
    $app = App::factory()->create();
    $collectionA = Collection::factory()->create(['app_id' => $app->id]);
    $collectionB = Collection::factory()->create(['app_id' => $app->id]);

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collectionA->id,
    ]);

    $repository = app(RecordRepository::class);
    $found = $repository->findForCollection($record->id, $collectionB);

    expect($found)->toBeNull();
});

test('findForCollection returns record when in same collection', function () {
    $app = App::factory()->create();
    $collection = Collection::factory()->create(['app_id' => $app->id]);
    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
    ]);

    $repository = app(RecordRepository::class);
    $found = $repository->findForCollection($record->id, $collection);

    expect($found)->not->toBeNull()
        ->and($found->id)->toBe($record->id);
});
