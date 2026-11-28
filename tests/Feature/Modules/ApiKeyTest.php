<?php

use App\Enums\AppKeyType;
use App\Models\User;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;

/*
|--------------------------------------------------------------------------
| App Key Management Tests (Unified app_keys)
|--------------------------------------------------------------------------
|
| Tests for the unified app key management API. The old api_keys table
| has been merged into app_keys. Routes use /keys instead of /apikeys.
|
*/

// ═══════════════════════════════════════════════════════════
// Key Generation (POST /api/apps/{app}/keys)
// ═══════════════════════════════════════════════════════════

test('app owner can generate an app key', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys", [
            'key_type' => AppKeyType::Read->value,
        ]);

    $response->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonStructure([
            'success',
            'data' => [
                'key' => ['id', 'app_id', 'key_type', 'is_revoked', 'is_active'],
                'raw_key',
                'warning',
            ],
        ]);

    expect($response->json('data.raw_key'))->toStartWith('mz_read_');
    expect($response->json('data.warning'))->toBe('Store this key securely. It will not be shown again.');
    expect($response->json('data.key.key_type'))->toBe('read');
    expect($response->json('data.key.is_active'))->toBeTrue();

    $this->assertDatabaseHas('app_keys', [
        'app_id' => $app->id,
        'key_type' => 'read',
        'is_revoked' => false,
    ]);
});

test('generated key raw_key prefix matches key type', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $prefixMap = [
        AppKeyType::Admin->value => 'mz_admin_',
        AppKeyType::Read->value => 'mz_read_',
        AppKeyType::Write->value => 'mz_write_',
    ];

    foreach ($prefixMap as $type => $prefix) {
        $response = $this->actingAs($user, 'sanctum')
            ->postJson("/api/apps/{$app->id}/keys", [
                'key_type' => $type,
            ]);

        $response->assertCreated();
        expect($response->json('data.raw_key'))->toStartWith($prefix);
    }
});

test('viewer cannot generate an app key', function () {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($viewer->id, ['role' => 'viewer']);

    $response = $this->actingAs($viewer, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys", [
            'key_type' => AppKeyType::Read->value,
        ]);

    $response->assertForbidden();
});

test('unauthenticated user cannot generate an app key', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $response = $this->postJson("/api/apps/{$app->id}/keys", [
        'key_type' => AppKeyType::Read->value,
    ]);

    $response->assertUnauthorized();
});

test('app key generation requires key_type', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys", []);

    $response->assertUnprocessable()
        ->assertJsonPath('success', false)
        ->assertJsonValidationErrors(['key_type']);
});

test('app key type must be valid', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys", [
            'key_type' => 'superadmin',
        ]);

    $response->assertUnprocessable()
        ->assertJsonPath('success', false)
        ->assertJsonValidationErrors(['key_type']);
});

test('app key generation accepts optional scopes and expires_at', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $expiresAt = now()->addMonth()->toDateTimeString();

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys", [
            'key_type' => AppKeyType::Write->value,
            'scopes' => ['collections.read', 'records.read'],
            'expires_at' => $expiresAt,
        ]);

    $response->assertCreated()
        ->assertJsonPath('success', true);

    $keyId = $response->json('data.key.id');

    $this->assertDatabaseHas('app_keys', [
        'id' => $keyId,
        'key_type' => 'write',
    ]);

    $key = AppKey::find($keyId);
    expect($key->scopes)->toBe(['collections.read', 'records.read']);
    expect($key->expires_at)->not->toBeNull();
});

// ═══════════════════════════════════════════════════════════
// Key Listing (GET /api/apps/{app}/keys)
// ═══════════════════════════════════════════════════════════

test('app owner can list app keys', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    AppKey::factory()->count(2)->create(['app_id' => $app->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/keys");

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonStructure([
            'success',
            'data',
            'meta' => ['total', 'limit', 'skip'],
        ]);
});

test('revoked keys are excluded from listing by default', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    AppKey::factory()->create(['app_id' => $app->id]);
    AppKey::factory()->revoked()->create(['app_id' => $app->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/keys");

    $response->assertOk();

    $activeCount = AppKey::query()
        ->where('app_id', $app->id)
        ->where('is_revoked', false)
        ->count();

    expect($response->json('meta.total'))->toBe($activeCount);
});

test('revoked keys are included when include_revoked is true', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    AppKey::factory()->create(['app_id' => $app->id]);
    AppKey::factory()->revoked()->create(['app_id' => $app->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/keys?include_revoked=1");

    $response->assertOk();

    $totalCount = AppKey::query()
        ->where('app_id', $app->id)
        ->count();

    expect($response->json('meta.total'))->toBe($totalCount);
});

// ═══════════════════════════════════════════════════════════
// Key Revocation (POST /api/apps/{app}/keys/{appKey}/revoke)
// ═══════════════════════════════════════════════════════════

test('app owner can revoke an app key', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    // An explicit revocable type: the factory's random type can be the application id,
    // which is not a credential and is refused with 422 (covered in ApiKeysP0Test).
    $appKey = AppKey::factory()->ofType(AppKeyType::RestApiKey)->create(['app_id' => $app->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys/{$appKey->id}/revoke");

    $response->assertOk()
        ->assertJsonPath('success', true);

    $this->assertDatabaseHas('app_keys', [
        'id' => $appKey->id,
        'is_revoked' => true,
    ]);

    expect($appKey->fresh()->revoked_at)->not->toBeNull();
});

test('revoking an already-revoked key returns error', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $appKey = AppKey::factory()->revoked()->create(['app_id' => $app->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys/{$appKey->id}/revoke");

    $response->assertBadRequest()
        ->assertJsonPath('success', false);
});

test('cannot revoke a key belonging to another app', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $otherApp = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $otherApp->users()->attach($user->id, ['role' => 'admin']);

    $otherKey = AppKey::factory()->create(['app_id' => $otherApp->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys/{$otherKey->id}/revoke");

    $response->assertNotFound();
});

// ═══════════════════════════════════════════════════════════
// Key Regeneration (POST /api/apps/{app}/keys/{appKey}/regenerate)
// ═══════════════════════════════════════════════════════════

test('app owner can regenerate an app key', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $appKey = AppKey::factory()->ofType(AppKeyType::Admin)->create(['app_id' => $app->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys/{$appKey->id}/regenerate");

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonStructure([
            'success',
            'data' => [
                'key' => ['id', 'app_id', 'key_type'],
                'raw_key',
                'warning',
            ],
        ]);

    expect($response->json('data.raw_key'))->toStartWith('mz_admin_');
    expect($response->json('data.key.key_type'))->toBe('admin');

    // Old key should be revoked
    $this->assertDatabaseHas('app_keys', [
        'id' => $appKey->id,
        'is_revoked' => true,
    ]);

    // New key should exist and be active
    $newKeyId = $response->json('data.key.id');
    expect($newKeyId)->not->toBe($appKey->id);
    $this->assertDatabaseHas('app_keys', [
        'id' => $newKeyId,
        'is_revoked' => false,
        'key_type' => 'admin',
    ]);
});

test('viewer cannot regenerate an app key', function () {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($viewer->id, ['role' => 'viewer']);

    $appKey = AppKey::factory()->create(['app_id' => $app->id]);

    $response = $this->actingAs($viewer, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys/{$appKey->id}/regenerate");

    $response->assertForbidden();
});

// ═══════════════════════════════════════════════════════════
// Key Hashing
// ═══════════════════════════════════════════════════════════

test('generated key is stored with a hash', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys", [
            'key_type' => AppKeyType::Read->value,
        ]);

    $response->assertCreated();

    $rawKey = $response->json('data.raw_key');
    $keyId = $response->json('data.key.id');
    $key = AppKey::find($keyId);

    expect($key->key_hash)->toBe(AppKey::hashKeyValue($rawKey));
    expect($key->verifyKeyValue($rawKey))->toBeTrue();
});
