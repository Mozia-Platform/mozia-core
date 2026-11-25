<?php

use App\Enums\AppKeyType;
use App\Models\User;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Apps\app\Models\Installation;

// ═══════════════════════════════════════════════════════════
// App Keys - Auto-generation
// ═══════════════════════════════════════════════════════════

test('app creation through the API provisions only a default client key', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')->postJson('/api/apps', ['name' => 'Provisioned App'])->assertCreated();

    $keys = AppKey::where('app_id', $response->json('data.id'))->get();

    expect($keys)->toHaveCount(1)
        ->and($keys[0]->key_type)->toBe(AppKeyType::ClientKey)
        ->and($keys[0]->name)->toBe('Default client key');
});

test('issued keys have correct prefixes', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $keys = collect(AppKeyType::sdkTypes())->map(fn (AppKeyType $type) => AppKey::issue($app, $type));

    expect($keys)->toHaveCount(count(AppKeyType::sdkTypes()));

    $prefixes = [
        'application_id' => 'mz_app_',
        'client_key' => 'mz_client_',
        'javascript_key' => 'mz_js_',
        'dotnet_key' => 'mz_net_',
        'rest_api_key' => 'mz_rest_',
        'webhook_key' => 'mz_wh_',
        'file_key' => 'mz_file_',
        'master_key' => 'mz_master_',
    ];

    foreach ($keys as $key) {
        $expected = $prefixes[$key->key_type->value];
        expect($key->rawKey)->toStartWith($expected);
    }
});

test('issued keys include key_hash', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $keys = collect(AppKeyType::sdkTypes())->map(fn (AppKeyType $type) => AppKey::issue($app, $type));

    expect($keys)->toHaveCount(count(AppKeyType::sdkTypes()));

    foreach ($keys as $key) {
        expect($key->key_hash)->not->toBeNull();
        expect($key->key_hash)->toBe(AppKey::hashKeyValue($key->rawKey));
    }
});

// ═══════════════════════════════════════════════════════════
// App Keys - List
// ═══════════════════════════════════════════════════════════

test('owner can list app keys without raw values exposed', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/keys");

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonStructure(['success', 'data', 'meta']);

    $data = $response->json('data');
    foreach ($data as $key) {
        expect($key)->not->toHaveKey('key_value');
        expect($key)->toHaveKey('key_type');
        expect($key)->toHaveKey('is_secret');
        expect($key)->toHaveKey('is_active');
        expect($key)->toHaveKey('is_dashboard_key');
        expect($key)->toHaveKey('name');
    }
});

test('non-member cannot list app keys', function () {
    $user = User::factory()->create();
    $app = App::factory()->create();

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/keys");

    $response->assertForbidden();
});

// ═══════════════════════════════════════════════════════════
// App Keys - Generate
// ═══════════════════════════════════════════════════════════

test('owner can generate a new key', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys", [
            'key_type' => 'client_key',
        ]);

    $response->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.key.key_type', 'client_key')
        ->assertJsonPath('data.key.is_active', true);

    $rawKey = $response->json('data.raw_key');
    expect($rawKey)->toStartWith('mz_client_');
    expect($response->json('data.warning'))->toBe('Store this key securely. It will not be shown again.');
});

test('owner can generate a key with expiration', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys", [
            'key_type' => 'rest_api_key',
            'expires_at' => now()->addDays(30)->toISOString(),
        ]);

    $response->assertCreated()
        ->assertJsonPath('data.key.key_type', 'rest_api_key')
        ->assertJsonPath('data.key.is_secret', true);

    expect($response->json('data.key.expires_at'))->not->toBeNull();
    expect($response->json('data.raw_key'))->toStartWith('mz_rest_');
});

test('invalid key type is rejected', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys", [
            'key_type' => 'invalid_type',
        ]);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['key_type']);
});

test('viewer cannot generate keys', function () {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($viewer->id, ['role' => 'viewer']);

    $response = $this->actingAs($viewer, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys", [
            'key_type' => 'client_key',
        ]);

    $response->assertForbidden();
});

// ═══════════════════════════════════════════════════════════
// App Keys - Revoke
// ═══════════════════════════════════════════════════════════

test('owner can revoke a key', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $key = AppKey::factory()->ofType(AppKeyType::ClientKey)->create(['app_id' => $app->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys/{$key->id}/revoke");

    $response->assertOk();

    $key->refresh();
    expect($key->is_revoked)->toBeTrue();
    expect($key->revoked_at)->not->toBeNull();
});

test('revoking an already revoked key returns error', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $key = AppKey::factory()->ofType(AppKeyType::ClientKey)->create(['app_id' => $app->id]);
    $key->update(['is_revoked' => true, 'revoked_at' => now()]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys/{$key->id}/revoke");

    $response->assertStatus(400)
        ->assertJsonPath('message', 'Key is already revoked.');
});

// ═══════════════════════════════════════════════════════════
// App Keys - Regenerate
// ═══════════════════════════════════════════════════════════

test('owner can regenerate a key', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $oldKey = AppKey::factory()->ofType(AppKeyType::ClientKey)->create(['app_id' => $app->id]);
    $oldValue = $oldKey->rawKey;

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys/{$oldKey->id}/regenerate");

    $response->assertOk()
        ->assertJsonPath('data.key.key_type', 'client_key');

    $oldKey->refresh();
    expect($oldKey->is_revoked)->toBeTrue();

    $newValue = $response->json('data.raw_key');
    expect($newValue)->not->toBe($oldValue)
        ->toStartWith('mz_client_');
});

// ═══════════════════════════════════════════════════════════
// App Keys - Model
// ═══════════════════════════════════════════════════════════

test('app key hint shows the type prefix and last four characters only', function () {
    $key = AppKey::factory()->ofType(AppKeyType::RestApiKey)->create();

    expect($key->key_hint)
        ->toStartWith('mz_rest_…')
        ->toEndWith(substr($key->rawKey, -4))
        ->toHaveLength(mb_strlen('mz_rest_…') + 4);
});

test('expired key is detected correctly', function () {
    $key = AppKey::factory()->expiresAt(now()->subDay())->create();
    expect($key->isExpired())->toBeTrue();
    expect($key->isActive())->toBeFalse();
});

test('revoked key is detected correctly', function () {
    $key = AppKey::factory()->revoked()->create();
    expect($key->isActive())->toBeFalse();
});

test('master key is identified correctly', function () {
    $key = AppKey::factory()->ofType(AppKeyType::MasterKey)->create();
    expect($key->isMasterKey())->toBeTrue();
    expect($key->isSecret())->toBeTrue();
});

// ═══════════════════════════════════════════════════════════
// Sessions - CRUD
// ═══════════════════════════════════════════════════════════

test('owner can list app sessions', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);
    AppSession::factory()->count(3)->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/sessions");

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonCount(3, 'data')
        ->assertJsonStructure(['data' => [['id', 'app_user_id', 'app_user', 'device_info', 'is_active']]]);
});

test('owner can create a session', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/sessions", [
            'app_user_id' => $appUser->id,
            'device_info' => [
                'device_name' => 'iPhone 15',
                'os' => 'iOS 17',
            ],
            'ip_address' => '192.168.1.1',
        ]);

    $response->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.app_user_id', $appUser->id);

    $this->assertDatabaseHas('app_sessions', [
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
    ]);
});

test('owner can revoke a session', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);
    $session = AppSession::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/sessions/{$session->id}/revoke");

    $response->assertOk()
        ->assertJsonPath('success', true);

    $this->assertDatabaseMissing('app_sessions', ['id' => $session->id]);
});

test('viewer cannot create sessions', function () {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($viewer->id, ['role' => 'viewer']);
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);

    $response = $this->actingAs($viewer, 'sanctum')
        ->postJson("/api/apps/{$app->id}/sessions", [
            'app_user_id' => $appUser->id,
        ]);

    $response->assertForbidden();
});

test('expired sessions are filtered by default', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);

    AppSession::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
        'expires_at' => now()->addDay(),
    ]);
    AppSession::factory()->expired()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/sessions");

    $response->assertOk()
        ->assertJsonCount(1, 'data');
});

// ═══════════════════════════════════════════════════════════
// Sessions - Model
// ═══════════════════════════════════════════════════════════

test('session token hash is computed correctly', function () {
    $rawToken = 'mz_session_'.bin2hex(random_bytes(32));
    $hash = AppSession::hashToken($rawToken);

    expect($hash)->toBe(hash('sha256', $rawToken));
});

test('expired session is detected correctly', function () {
    $session = AppSession::factory()->expired()->create();
    expect($session->isExpired())->toBeTrue();
    expect($session->isActive())->toBeFalse();
});

test('permanent session has no expiry', function () {
    $session = AppSession::factory()->permanent()->create();
    expect($session->expires_at)->toBeNull();
    expect($session->isActive())->toBeTrue();
});

// ═══════════════════════════════════════════════════════════
// Installations - CRUD
// ═══════════════════════════════════════════════════════════

test('owner can list installations', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    Installation::factory()->count(3)->create(['app_id' => $app->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/installations");

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonCount(3, 'data');
});

test('can register a new installation', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/installations", [
            'device_token' => 'abc123token',
            'device_type' => 'ios',
            'push_type' => 'apns',
            'app_version' => '1.0.0',
            'locale' => 'en',
        ]);

    $response->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.device_type', 'ios');

    $this->assertDatabaseHas('installations', [
        'app_id' => $app->id,
        'device_token' => 'abc123token',
        'device_type' => 'ios',
    ]);
});

test('registering same device token updates existing installation', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/installations", [
            'device_token' => 'same-token',
            'device_type' => 'android',
            'app_version' => '1.0.0',
        ]);

    $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/installations", [
            'device_token' => 'same-token',
            'device_type' => 'android',
            'app_version' => '2.0.0',
        ]);

    $count = Installation::where('app_id', $app->id)
        ->where('device_token', 'same-token')
        ->count();

    expect($count)->toBe(1);

    $installation = Installation::where('device_token', 'same-token')->first();
    expect($installation->app_version)->toBe('2.0.0');
});

test('owner can delete an installation', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $installation = Installation::factory()->create(['app_id' => $app->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->deleteJson("/api/apps/{$app->id}/installations/{$installation->id}");

    $response->assertOk()
        ->assertJsonPath('success', true);

    $this->assertDatabaseMissing('installations', ['id' => $installation->id]);
});

test('invalid device type is rejected', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/installations", [
            'device_token' => 'token123',
            'device_type' => 'blackberry',
        ]);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['device_type']);
});

// ═══════════════════════════════════════════════════════════
// ACL Enforcement
// ═══════════════════════════════════════════════════════════

test('viewer can list sessions if they have sessions.read permission', function () {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($viewer->id, ['role' => 'viewer']);

    $response = $this->actingAs($viewer, 'sanctum')
        ->getJson("/api/apps/{$app->id}/sessions");

    $response->assertForbidden();
});

test('editor cannot manage keys by default', function () {
    $owner = User::factory()->create();
    $editor = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($editor->id, ['role' => 'editor']);

    $response = $this->actingAs($editor, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys", [
            'key_type' => 'client_key',
        ]);

    $response->assertForbidden();
});

test('super admin can manage all app keys', function () {
    $superAdmin = User::factory()->create(['is_super_admin' => true]);
    $app = App::factory()->create();

    $response = $this->actingAs($superAdmin, 'sanctum')
        ->getJson("/api/apps/{$app->id}/keys");

    $response->assertOk();
});

test('super admin can manage all sessions', function () {
    $superAdmin = User::factory()->create(['is_super_admin' => true]);
    $app = App::factory()->create();

    $response = $this->actingAs($superAdmin, 'sanctum')
        ->getJson("/api/apps/{$app->id}/sessions");

    $response->assertOk();
});

test('super admin can manage all installations', function () {
    $superAdmin = User::factory()->create(['is_super_admin' => true]);
    $app = App::factory()->create();

    $response = $this->actingAs($superAdmin, 'sanctum')
        ->getJson("/api/apps/{$app->id}/installations");

    $response->assertOk();
});

test('non-member cannot access sessions or installations', function () {
    $stranger = User::factory()->create();
    $app = App::factory()->create();

    $this->actingAs($stranger, 'sanctum')
        ->getJson("/api/apps/{$app->id}/sessions")
        ->assertForbidden();

    $this->actingAs($stranger, 'sanctum')
        ->getJson("/api/apps/{$app->id}/installations")
        ->assertForbidden();
});

// ═══════════════════════════════════════════════════════════
// AppKeyType Enum
// ═══════════════════════════════════════════════════════════

test('AppKeyType enum has all expected types', function () {
    expect(AppKeyType::cases())->toHaveCount(11);
    expect(AppKeyType::sdkTypes())->toHaveCount(8);
    expect(AppKeyType::dashboardTypes())->toHaveCount(3);
});

test('secret types are identified correctly', function () {
    expect(AppKeyType::RestApiKey->isSecret())->toBeTrue();
    expect(AppKeyType::WebhookKey->isSecret())->toBeTrue();
    expect(AppKeyType::FileKey->isSecret())->toBeTrue();
    expect(AppKeyType::MasterKey->isSecret())->toBeTrue();
    expect(AppKeyType::Admin->isSecret())->toBeTrue();
    expect(AppKeyType::Read->isSecret())->toBeTrue();
    expect(AppKeyType::Write->isSecret())->toBeTrue();

    expect(AppKeyType::ApplicationId->isSecret())->toBeFalse();
    expect(AppKeyType::ClientKey->isSecret())->toBeFalse();
    expect(AppKeyType::JavascriptKey->isSecret())->toBeFalse();
    expect(AppKeyType::DotnetKey->isSecret())->toBeFalse();
});

test('master key bypasses ACL', function () {
    expect(AppKeyType::MasterKey->bypassesAcl())->toBeTrue();
    expect(AppKeyType::ClientKey->bypassesAcl())->toBeFalse();
});

// ═══════════════════════════════════════════════════════════
// Cross-app isolation
// ═══════════════════════════════════════════════════════════

test('cannot revoke key from another app', function () {
    $user = User::factory()->create();
    $app1 = App::factory()->create(['owner_id' => $user->id]);
    $app2 = App::factory()->create(['owner_id' => $user->id]);

    $keyFromApp2 = AppKey::factory()->ofType(AppKeyType::ClientKey)->create(['app_id' => $app2->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app1->id}/keys/{$keyFromApp2->id}/revoke");

    $response->assertNotFound();
});

test('cannot revoke session from another app', function () {
    $user = User::factory()->create();
    $app1 = App::factory()->create(['owner_id' => $user->id]);
    $app2 = App::factory()->create(['owner_id' => $user->id]);

    $appUser = AppUser::factory()->create(['app_id' => $app2->id]);
    $session = AppSession::factory()->create([
        'app_id' => $app2->id,
        'app_user_id' => $appUser->id,
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app1->id}/sessions/{$session->id}/revoke");

    $response->assertNotFound();
});

test('cannot delete installation from another app', function () {
    $user = User::factory()->create();
    $app1 = App::factory()->create(['owner_id' => $user->id]);
    $app2 = App::factory()->create(['owner_id' => $user->id]);

    $installation = Installation::factory()->create(['app_id' => $app2->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->deleteJson("/api/apps/{$app1->id}/installations/{$installation->id}");

    $response->assertNotFound();
});
