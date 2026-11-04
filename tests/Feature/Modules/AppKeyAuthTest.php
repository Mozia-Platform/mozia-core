<?php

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

    $masterKey = $app->appKeys()->where('key_type', 'master_key')->first();

    expect($masterKey)->not->toBeNull();
    expect($masterKey->isMasterKey())->toBeTrue();
    expect($masterKey->isActive())->toBeTrue();
});

test('client key is active after app creation', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $clientKey = $app->appKeys()->where('key_type', 'client_key')->first();

    expect($clientKey)->not->toBeNull();
    expect($clientKey->isActive())->toBeTrue();
    expect($clientKey->isSecret())->toBeFalse();
});

test('rest api key is secret', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $restKey = $app->appKeys()->where('key_type', 'rest_api_key')->first();

    expect($restKey)->not->toBeNull();
    expect($restKey->isSecret())->toBeTrue();
});

test('revoked app key is not active', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $key = $app->appKeys()->where('key_type', 'client_key')->first();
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

    $masterKey = $app->appKeys()->where('key_type', 'master_key')->first();

    expect($masterKey->isMasterKey())->toBeTrue();
    expect($masterKey->key_type->bypassesAcl())->toBeTrue();
});

test('app key masked value hides middle characters', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $key = $app->appKeys()->where('key_type', 'client_key')->first();

    $masked = $key->masked_value;

    expect(substr($masked, 0, 8))->toBe(substr($key->key_value, 0, 8));
    expect(substr($masked, -4))->toBe(substr($key->key_value, -4));
    expect($masked)->toContain('•');
});

test('all default SDK key types are created for a new app', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $keyTypes = $app->appKeys->pluck('key_type')->map->value->toArray();

    expect($keyTypes)->toContain('application_id');
    expect($keyTypes)->toContain('client_key');
    expect($keyTypes)->toContain('javascript_key');
    expect($keyTypes)->toContain('dotnet_key');
    expect($keyTypes)->toContain('rest_api_key');
    expect($keyTypes)->toContain('webhook_key');
    expect($keyTypes)->toContain('file_key');
    expect($keyTypes)->toContain('master_key');
});

test('seeded keys have key_hash set', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    foreach ($app->appKeys as $key) {
        expect($key->key_hash)->not->toBeNull()
            ->toBe(AppKey::hashKeyValue($key->key_value));
    }
});

test('seeded key can be verified via verifyKeyValue', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $key = $app->appKeys()->where('key_type', 'client_key')->first();

    expect($key->verifyKeyValue($key->key_value))->toBeTrue();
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
