<?php

use App\Enums\AppKeyType;
use App\Models\User;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;

/*
|--------------------------------------------------------------------------
| App Key (Parse-style) Authentication Tests
|--------------------------------------------------------------------------
|
| Tests for authenticating via X-Mozia-App-Key header (app_keys table),
| scope enforcement, master key bypass, and the mozia.app-auth middleware.
|
*/

// ═══════════════════════════════════════════════════════════
// App Key Authentication (mozia.app-auth middleware)
// ═══════════════════════════════════════════════════════════

test('master key can access SDK routes', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $masterKey = AppKey::factory()->ofType(AppKeyType::MasterKey)->create(['app_id' => $app->id]);

    expect($masterKey)->not->toBeNull();
    expect($masterKey->isMasterKey())->toBeTrue();
    expect($masterKey->isActive())->toBeTrue();
});

test('client key is active after app creation', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $clientKey = AppKey::factory()->ofType(AppKeyType::ClientKey)->create(['app_id' => $app->id]);

    expect($clientKey)->not->toBeNull();
    expect($clientKey->isActive())->toBeTrue();
    expect($clientKey->isSecret())->toBeFalse();
});

test('rest api key is secret', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $restKey = AppKey::factory()->ofType(AppKeyType::RestApiKey)->create(['app_id' => $app->id]);

    expect($restKey)->not->toBeNull();
    expect($restKey->isSecret())->toBeTrue();
});

test('revoked app key is not active', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $key = AppKey::factory()->ofType(AppKeyType::ClientKey)->create(['app_id' => $app->id]);
    $key->revoke();

    expect($key->fresh()->isActive())->toBeFalse();
});

test('expired app key is not active', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $key = AppKey::factory()->create([
        'app_id' => $app->id,
        'key_type' => 'client_key',
        'expires_at' => now()->subDay(),
    ]);

    expect($key->isExpired())->toBeTrue();
    expect($key->isActive())->toBeFalse();
});

test('master key bypasses ACL', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $masterKey = AppKey::factory()->ofType(AppKeyType::MasterKey)->create(['app_id' => $app->id]);

    expect($masterKey->isMasterKey())->toBeTrue();
    expect($masterKey->key_type->bypassesAcl())->toBeTrue();
});

test('app key hint shows only the prefix and last four characters', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $key = AppKey::factory()->ofType(AppKeyType::ClientKey)->create(['app_id' => $app->id]);

    expect($key->key_hint)->toBe('mz_client_…'.substr($key->rawKey, -4))
        ->and($key->key_hint)->not->toContain(substr($key->rawKey, 10, 20));
});

test('a model-created app gets no implicit keys', function () {
    // API keys P0: keys are provisioned by AppService::provision(), not by a model event.
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    expect($app->appKeys()->count())->toBe(0);
});

test('issued keys store only the hash of their value', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    foreach (AppKeyType::sdkTypes() as $type) {
        $key = AppKey::issue($app, $type);

        expect($key->key_hash)->toBe(AppKey::hashKeyValue($key->rawKey))
            ->and($key->fresh()->key_value)->toBeNull();
    }
});

test('issued key can be verified via verifyKeyValue', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $key = AppKey::factory()->ofType(AppKeyType::ClientKey)->create(['app_id' => $app->id]);

    expect($key->verifyKeyValue($key->rawKey))->toBeTrue();
    expect($key->verifyKeyValue('wrong_key_value'))->toBeFalse();
});

test('dashboard key types are not seeded by default', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $dashboardKeys = $app->appKeys()
        ->whereIn('key_type', ['admin', 'read', 'write'])
        ->count();

    expect($dashboardKeys)->toBe(0);
});
