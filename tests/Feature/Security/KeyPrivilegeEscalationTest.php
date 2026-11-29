<?php

use App\Enums\AppKeyType;
use App\Enums\Permission;
use App\Models\User;
use App\Support\Security\AppKeyCapabilityRegistry;
use Illuminate\Testing\TestResponse;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppRole;

/**
 * MZ-2026-009 — an API key never issues or revokes a key with more power than itself.
 *
 * Up to 1.1.1 the key routes checked only `keys.manage`, which the `admin` type holds.
 * An admin key -- even one narrowed with per-key scopes -- could create a master key
 * (which ignores scopes and bypasses record ACLs), rotate an existing master key to
 * receive a working copy of it, or revoke it. Now an API key principal:
 * - creates or rotates a master key only if it is a master key;
 * - creates or rotates only keys whose effective capabilities (type capabilities,
 *   narrowed by scopes) are a subset of its own;
 * - if it expires, creates or rotates only keys that expire no later than it does;
 * - revokes only keys whose every capability it holds.
 *
 * Refinement 5.1: a dashboard member (session, Sanctum or CLI token) with `keys.manage`
 * manages every key except a master key. Creating, rotating or revoking a master key
 * also needs the app owner, the system Admin role (`is_system` and slug `admin`, not a
 * custom role named or slugged "admin") or a super admin (AppPolicy::manageMasterKeys).
 *
 * Refinement 5.2: a key issued by an expiring API key never outlives it -- no missing
 * expiry, no later expiry, by creation or by rotation. No route edits `expires_at`.
 * Dashboard members are not keys and have no issuer expiry.
 */
dataset('kesc keys an unscoped admin key may create', [
    'admin' => AppKeyType::Admin,
    'write' => AppKeyType::Write,
    'read' => AppKeyType::Read,
    'rest api key' => AppKeyType::RestApiKey,
    'file key' => AppKeyType::FileKey,
    'webhook key' => AppKeyType::WebhookKey,
    'client key' => AppKeyType::ClientKey,
    'javascript key' => AppKeyType::JavascriptKey,
    'dotnet key' => AppKeyType::DotnetKey,
]);

dataset('kesc keys without keys.manage', [
    'rest api key' => AppKeyType::RestApiKey,
    'write' => AppKeyType::Write,
    'read' => AppKeyType::Read,
    'file key' => AppKeyType::FileKey,
    'webhook key' => AppKeyType::WebhookKey,
    'client key' => AppKeyType::ClientKey,
    'javascript key' => AppKeyType::JavascriptKey,
    'dotnet key' => AppKeyType::DotnetKey,
]);

dataset('kesc privileged key types', [
    'master key' => AppKeyType::MasterKey,
    'admin' => AppKeyType::Admin,
]);

/** An app with an owner who holds the system admin role. */
function kescApp(): App
{
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);

    return $app;
}

/**
 * @param  array<int, string>|null  $scopes
 */
function kescKey(App $app, AppKeyType $type, ?array $scopes = null, ?DateTimeInterface $expiresAt = null): AppKey
{
    $factory = AppKey::factory()->ofType($type);

    if ($scopes !== null) {
        $factory = $factory->withScopes($scopes);
    }

    if ($expiresAt !== null) {
        $factory = $factory->expiresAt($expiresAt);
    }

    return $factory->create(['app_id' => $app->id]);
}

/** @return array<string, string> */
function kescHeaders(AppKey $key): array
{
    return ['X-Mozia-Api-Key' => (string) $key->rawKey];
}

function kescCount(App $app): int
{
    return AppKey::query()->where('app_id', $app->id)->count();
}

// ── Create: authorized ──────────────────────────────────────

test('a master key can create a key of any credential type, including another master key', function (AppKeyType $type) {
    $app = kescApp();
    $master = kescKey($app, AppKeyType::MasterKey);

    $this->postJson("/api/apps/{$app->id}/keys", ['key_type' => $type->value], kescHeaders($master))
        ->assertCreated()
        ->assertJsonPath('data.key.key_type', $type->value);
})->with([
    'master key' => AppKeyType::MasterKey,
    'admin' => AppKeyType::Admin,
    'write' => AppKeyType::Write,
    'rest api key' => AppKeyType::RestApiKey,
    'client key' => AppKeyType::ClientKey,
]);

test('an unscoped admin key can create every key type below or equal to it', function (AppKeyType $type) {
    $app = kescApp();
    $admin = kescKey($app, AppKeyType::Admin);

    $this->postJson("/api/apps/{$app->id}/keys", ['key_type' => $type->value], kescHeaders($admin))
        ->assertCreated()
        ->assertJsonPath('data.key.key_type', $type->value);
})->with('kesc keys an unscoped admin key may create');

test('a scoped admin key can create keys narrowed to scopes it holds', function () {
    $app = kescApp();
    $admin = kescKey($app, AppKeyType::Admin, ['keys.manage', 'records.read', 'records.create']);

    $this->postJson("/api/apps/{$app->id}/keys", [
        'key_type' => AppKeyType::Write->value,
        'scopes' => ['records.read', 'records.create'],
    ], kescHeaders($admin))
        ->assertCreated()
        ->assertJsonPath('data.key.scopes', ['records.read', 'records.create']);

    $this->postJson("/api/apps/{$app->id}/keys", [
        'key_type' => AppKeyType::Admin->value,
        'scopes' => ['keys.manage', 'records.read'],
    ], kescHeaders($admin))
        ->assertCreated()
        ->assertJsonPath('data.key.key_type', 'admin');
});

// ── Create: refused ─────────────────────────────────────────

test('an admin key cannot create a master key, with or without scopes', function (?array $scopes) {
    $app = kescApp();
    $admin = kescKey($app, AppKeyType::Admin);
    $before = kescCount($app);

    $payload = ['key_type' => AppKeyType::MasterKey->value];
    if ($scopes !== null) {
        $payload['scopes'] = $scopes;
    }

    $this->postJson("/api/apps/{$app->id}/keys", $payload, kescHeaders($admin))
        ->assertForbidden()
        ->assertJsonPath('success', false)
        ->assertJsonPath('code', 'FORBIDDEN')
        ->assertJsonPath('message', 'Only a master key can create a master key.');

    expect(kescCount($app))->toBe($before)
        ->and(AppKey::query()->where('app_id', $app->id)->where('key_type', 'master_key')->exists())->toBeFalse();
})->with([
    'no scopes' => [null],
    'scopes it holds' => [['records.read']],
]);

test('a scoped admin key cannot create a master key', function () {
    $app = kescApp();
    $admin = kescKey($app, AppKeyType::Admin, ['keys.manage']);
    $before = kescCount($app);

    $this->postJson("/api/apps/{$app->id}/keys", ['key_type' => 'master_key'], kescHeaders($admin))
        ->assertForbidden()
        ->assertJsonPath('message', 'Only a master key can create a master key.');

    expect(kescCount($app))->toBe($before);
});

test('a scoped admin key cannot create a key with wider scopes than its own', function () {
    $app = kescApp();
    $admin = kescKey($app, AppKeyType::Admin, ['keys.manage', 'records.read']);
    $before = kescCount($app);

    // A narrowed key that adds one capability the caller lacks.
    $this->postJson("/api/apps/{$app->id}/keys", [
        'key_type' => AppKeyType::Write->value,
        'scopes' => ['records.read', 'records.create'],
    ], kescHeaders($admin))
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN')
        ->assertJsonPath('message', 'This API key cannot create a key with capabilities it does not hold: records.create.');

    // Unscoped keys carry their whole type set.
    foreach ([AppKeyType::Admin, AppKeyType::Write, AppKeyType::Read, AppKeyType::RestApiKey] as $type) {
        $response = $this->postJson("/api/apps/{$app->id}/keys", ['key_type' => $type->value], kescHeaders($admin))
            ->assertForbidden();

        expect($response->json('message'))
            ->toStartWith('This API key cannot create a key with capabilities it does not hold: ');
    }

    // An empty scope list means the whole type set too.
    $this->postJson("/api/apps/{$app->id}/keys", [
        'key_type' => AppKeyType::Read->value,
        'scopes' => [],
    ], kescHeaders($admin))->assertForbidden();

    expect(kescCount($app))->toBe($before);
});

test('a key without keys.manage cannot create any key', function (AppKeyType $callerType) {
    $app = kescApp();
    $caller = kescKey($app, $callerType);
    $before = kescCount($app);

    foreach ([AppKeyType::MasterKey, AppKeyType::Admin, AppKeyType::Write, AppKeyType::Read, AppKeyType::ClientKey] as $type) {
        $this->postJson("/api/apps/{$app->id}/keys", ['key_type' => $type->value], kescHeaders($caller))
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');
    }

    expect(kescCount($app))->toBe($before);
})->with('kesc keys without keys.manage');

test('a REST API key is refused key creation for lack of keys.manage', function () {
    $app = kescApp();
    $rest = kescKey($app, AppKeyType::RestApiKey);

    $this->postJson("/api/apps/{$app->id}/keys", ['key_type' => 'admin'], kescHeaders($rest))
        ->assertForbidden()
        ->assertJsonPath('message', 'This API key does not have the required capability: keys.manage.');
});

test('a write key scoped to keys.manage still cannot manage keys', function () {
    $app = kescApp();
    $write = kescKey($app, AppKeyType::Write, ['keys.manage']);
    $before = kescCount($app);

    $this->postJson("/api/apps/{$app->id}/keys", ['key_type' => 'master_key'], kescHeaders($write))
        ->assertForbidden();

    expect(kescCount($app))->toBe($before);
});

test('a privileged key of another app cannot create, rotate or revoke keys here', function (AppKeyType $type) {
    $app = kescApp();
    $target = kescKey($app, AppKeyType::RestApiKey);
    $foreign = kescKey(kescApp(), $type);
    $before = kescCount($app);

    $this->postJson("/api/apps/{$app->id}/keys", ['key_type' => 'master_key'], kescHeaders($foreign))
        ->assertForbidden()
        ->assertJsonPath('message', 'API key does not belong to this application.');
    $this->postJson("/api/apps/{$app->id}/keys/{$target->id}/regenerate", [], kescHeaders($foreign))
        ->assertForbidden()
        ->assertJsonPath('message', 'API key does not belong to this application.');
    $this->postJson("/api/apps/{$app->id}/keys/{$target->id}/revoke", [], kescHeaders($foreign))
        ->assertForbidden()
        ->assertJsonPath('message', 'API key does not belong to this application.');

    expect(kescCount($app))->toBe($before)
        ->and($target->fresh()->is_revoked)->toBeFalse();
})->with('kesc privileged key types');

test('a privileged key cannot reach another app\'s key through its own app', function (AppKeyType $type) {
    $app = kescApp();
    $caller = kescKey($app, $type);
    $otherApp = kescApp();
    $foreignMaster = kescKey($otherApp, AppKeyType::MasterKey);

    $this->postJson("/api/apps/{$app->id}/keys/{$foreignMaster->id}/regenerate", [], kescHeaders($caller))
        ->assertNotFound();
    $this->postJson("/api/apps/{$app->id}/keys/{$foreignMaster->id}/revoke", [], kescHeaders($caller))
        ->assertNotFound();

    expect($foreignMaster->fresh()->is_revoked)->toBeFalse()
        ->and(kescCount($otherApp))->toBe(1);
})->with('kesc privileged key types');

// ── Lifetime ────────────────────────────────────────────────

test('an expiring admin key creates only keys that expire no later than it does', function () {
    $app = kescApp();
    $admin = kescKey($app, AppKeyType::Admin, null, now()->addDay());
    $before = kescCount($app);

    $this->postJson("/api/apps/{$app->id}/keys", ['key_type' => 'rest_api_key'], kescHeaders($admin))
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN')
        ->assertJsonPath('message', 'This API key expires, so it cannot create a key that outlives it.');

    $this->postJson("/api/apps/{$app->id}/keys", [
        'key_type' => 'rest_api_key',
        'expires_at' => now()->addDays(2)->toDateTimeString(),
    ], kescHeaders($admin))->assertForbidden();

    expect(kescCount($app))->toBe($before);

    $this->postJson("/api/apps/{$app->id}/keys", [
        'key_type' => 'rest_api_key',
        'expires_at' => now()->addHours(12)->toDateTimeString(),
    ], kescHeaders($admin))->assertCreated();
});

test('an expiring master key cannot create a key that outlives it', function () {
    $app = kescApp();
    $master = kescKey($app, AppKeyType::MasterKey, null, now()->addDay());

    $this->postJson("/api/apps/{$app->id}/keys", ['key_type' => 'master_key'], kescHeaders($master))
        ->assertForbidden()
        ->assertJsonPath('message', 'This API key expires, so it cannot create a key that outlives it.');

    $this->postJson("/api/apps/{$app->id}/keys", [
        'key_type' => 'master_key',
        'expires_at' => now()->addHours(12)->toDateTimeString(),
    ], kescHeaders($master))->assertCreated();
});

// ── Rotate ──────────────────────────────────────────────────

test('an admin key cannot rotate a master key', function () {
    $app = kescApp();
    $admin = kescKey($app, AppKeyType::Admin);
    $master = kescKey($app, AppKeyType::MasterKey);
    $before = kescCount($app);

    $this->postJson("/api/apps/{$app->id}/keys/{$master->id}/regenerate", [], kescHeaders($admin))
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN')
        ->assertJsonPath('message', 'Only a master key can rotate a master key.')
        ->assertJsonMissingPath('data.raw_key');

    expect($master->fresh()->is_revoked)->toBeFalse()
        ->and(kescCount($app))->toBe($before);
});

test('a scoped admin key cannot rotate a key wider than itself, scopes being copied', function () {
    $app = kescApp();
    $admin = kescKey($app, AppKeyType::Admin, ['keys.manage', 'records.read']);
    $rest = kescKey($app, AppKeyType::RestApiKey);
    $scopedWrite = kescKey($app, AppKeyType::Write, ['records.read', 'records.delete']);
    $before = kescCount($app);

    $this->postJson("/api/apps/{$app->id}/keys/{$rest->id}/regenerate", [], kescHeaders($admin))
        ->assertForbidden();

    $this->postJson("/api/apps/{$app->id}/keys/{$scopedWrite->id}/regenerate", [], kescHeaders($admin))
        ->assertForbidden()
        ->assertJsonPath('message', 'This API key cannot rotate a key with capabilities it does not hold: records.delete.');

    expect($rest->fresh()->is_revoked)->toBeFalse()
        ->and($scopedWrite->fresh()->is_revoked)->toBeFalse()
        ->and(kescCount($app))->toBe($before);
});

test('an admin key can rotate a lesser key, which keeps its scopes', function () {
    $app = kescApp();
    $admin = kescKey($app, AppKeyType::Admin);
    $write = kescKey($app, AppKeyType::Write, ['records.read']);

    $response = $this->postJson("/api/apps/{$app->id}/keys/{$write->id}/regenerate", [], kescHeaders($admin))
        ->assertOk()
        ->assertJsonPath('data.key.key_type', 'write')
        ->assertJsonPath('data.key.scopes', ['records.read']);

    expect($response->json('data.raw_key'))->toStartWith('mz_write_')
        ->and($write->fresh()->is_revoked)->toBeTrue();
});

test('an admin key can rotate itself', function () {
    $app = kescApp();
    $admin = kescKey($app, AppKeyType::Admin, ['keys.manage', 'records.read']);

    $this->postJson("/api/apps/{$app->id}/keys/{$admin->id}/regenerate", [], kescHeaders($admin))
        ->assertOk()
        ->assertJsonPath('data.key.key_type', 'admin')
        ->assertJsonPath('data.key.scopes', ['keys.manage', 'records.read']);
});

test('a master key can rotate a master key', function () {
    $app = kescApp();
    $master = kescKey($app, AppKeyType::MasterKey);
    $other = kescKey($app, AppKeyType::MasterKey);

    $this->postJson("/api/apps/{$app->id}/keys/{$other->id}/regenerate", [], kescHeaders($master))
        ->assertOk()
        ->assertJsonPath('data.key.key_type', 'master_key');

    expect($other->fresh()->is_revoked)->toBeTrue();
});

test('an expiring admin key cannot rotate a key that does not expire', function () {
    $app = kescApp();
    $admin = kescKey($app, AppKeyType::Admin, null, now()->addDay());
    $rest = kescKey($app, AppKeyType::RestApiKey);

    $this->postJson("/api/apps/{$app->id}/keys/{$rest->id}/regenerate", [], kescHeaders($admin))
        ->assertForbidden()
        ->assertJsonPath('message', 'This API key expires, so it cannot rotate a key that outlives it.');

    expect($rest->fresh()->is_revoked)->toBeFalse();
});

test('a key without keys.manage cannot rotate any key', function (AppKeyType $callerType) {
    $app = kescApp();
    $caller = kescKey($app, $callerType);
    $target = kescKey($app, AppKeyType::Read);
    $before = kescCount($app);

    $this->postJson("/api/apps/{$app->id}/keys/{$target->id}/regenerate", [], kescHeaders($caller))
        ->assertForbidden();

    expect($target->fresh()->is_revoked)->toBeFalse()
        ->and(kescCount($app))->toBe($before);
})->with('kesc keys without keys.manage');

// ── Revoke ──────────────────────────────────────────────────

test('an admin key cannot revoke a master key', function () {
    $app = kescApp();
    $admin = kescKey($app, AppKeyType::Admin);
    $master = kescKey($app, AppKeyType::MasterKey);

    $this->postJson("/api/apps/{$app->id}/keys/{$master->id}/revoke", [], kescHeaders($admin))
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN')
        ->assertJsonPath('message', 'Only a master key can revoke a master key.');

    expect($master->fresh()->is_revoked)->toBeFalse();
});

test('a scoped admin key cannot revoke a key wider than itself', function () {
    $app = kescApp();
    $admin = kescKey($app, AppKeyType::Admin, ['keys.manage', 'records.read']);
    $otherAdmin = kescKey($app, AppKeyType::Admin);
    $write = kescKey($app, AppKeyType::Write);

    foreach ([$otherAdmin, $write] as $target) {
        $response = $this->postJson("/api/apps/{$app->id}/keys/{$target->id}/revoke", [], kescHeaders($admin))
            ->assertForbidden();

        expect($response->json('message'))
            ->toStartWith('This API key cannot revoke a key with capabilities it does not hold: ')
            ->and($target->fresh()->is_revoked)->toBeFalse();
    }
});

test('an admin key can revoke lesser and equal keys, an expiring one included', function () {
    $app = kescApp();
    $admin = kescKey($app, AppKeyType::Admin, null, now()->addDay());
    $rest = kescKey($app, AppKeyType::RestApiKey);
    $otherAdmin = kescKey($app, AppKeyType::Admin);

    $this->postJson("/api/apps/{$app->id}/keys/{$rest->id}/revoke", [], kescHeaders($admin))->assertOk();
    $this->postJson("/api/apps/{$app->id}/keys/{$otherAdmin->id}/revoke", [], kescHeaders($admin))->assertOk();

    expect($rest->fresh()->is_revoked)->toBeTrue()
        ->and($otherAdmin->fresh()->is_revoked)->toBeTrue();
});

test('a master key can revoke admin and master keys', function () {
    $app = kescApp();
    $master = kescKey($app, AppKeyType::MasterKey);
    $admin = kescKey($app, AppKeyType::Admin);
    $otherMaster = kescKey($app, AppKeyType::MasterKey);

    $this->postJson("/api/apps/{$app->id}/keys/{$admin->id}/revoke", [], kescHeaders($master))->assertOk();
    $this->postJson("/api/apps/{$app->id}/keys/{$otherMaster->id}/revoke", [], kescHeaders($master))->assertOk();

    expect($admin->fresh()->is_revoked)->toBeTrue()
        ->and($otherMaster->fresh()->is_revoked)->toBeTrue();
});

test('a key without keys.manage cannot revoke any key', function (AppKeyType $callerType) {
    $app = kescApp();
    $caller = kescKey($app, $callerType);
    $target = kescKey($app, AppKeyType::Read);

    $this->postJson("/api/apps/{$app->id}/keys/{$target->id}/revoke", [], kescHeaders($caller))
        ->assertForbidden();

    expect($target->fresh()->is_revoked)->toBeFalse();
})->with('kesc keys without keys.manage');

// ── Dashboard members: master keys need more than keys.manage (5.1) ──

/** The `data-page` payload Inertia serializes into the document. */
function kescProps(TestResponse $response): array
{
    preg_match('/data-page="([^"]*)"/', (string) $response->getContent(), $m);

    return json_decode(html_entity_decode($m[1] ?? '{}', ENT_QUOTES), true)['props'] ?? [];
}

/**
 * A member of $app whose role is the custom role $slug, holding $permissions.
 *
 * @param  array<string, bool>  $permissions
 */
function kescCustomMember(App $app, string $slug, array $permissions, string $name = 'Kesc custom role'): User
{
    $member = User::factory()->create();
    AppRole::query()->updateOrCreate(['app_id' => $app->id, 'slug' => $slug], [
        'name' => $name,
        'is_system' => false,
        'permissions' => $permissions,
    ]);
    $app->users()->attach($member->id, ['role' => $slug]);

    return $member;
}

/** A member of $app holding the seeded system Admin role. */
function kescSystemAdmin(App $app): User
{
    $member = User::factory()->create();
    $app->users()->attach($member->id, ['role' => 'admin']);

    return $member;
}

/**
 * $user creates a master key, rotates it and revokes the rotated copy; each step succeeds.
 */
function kescAssertManagesMasterKeys(User $user, App $app): void
{
    $created = test()->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys", ['key_type' => 'master_key'])
        ->assertCreated()
        ->assertJsonPath('data.key.key_type', 'master_key');

    $rotated = test()->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys/{$created->json('data.key.id')}/regenerate")
        ->assertOk()
        ->assertJsonPath('data.key.key_type', 'master_key');

    test()->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys/{$rotated->json('data.key.id')}/revoke")
        ->assertOk();

    expect(AppKey::query()->findOrFail($rotated->json('data.key.id'))->is_revoked)->toBeTrue();
}

/**
 * $user is refused creating, rotating and revoking a master key; nothing changes.
 */
function kescAssertRefusedMasterKeys(User $user, App $app): void
{
    $master = kescKey($app, AppKeyType::MasterKey);
    $before = kescCount($app);

    foreach ([
        'create' => ['/keys', ['key_type' => 'master_key']],
        'rotate' => ["/keys/{$master->id}/regenerate", []],
        'revoke' => ["/keys/{$master->id}/revoke", []],
    ] as $verb => [$path, $payload]) {
        test()->actingAs($user, 'sanctum')
            ->postJson("/api/apps/{$app->id}{$path}", $payload)
            ->assertForbidden()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'FORBIDDEN')
            ->assertJsonPath('message', "Only the app owner or a member of the system Admin role can {$verb} a master key.")
            ->assertJsonMissingPath('data.raw_key');
    }

    expect(kescCount($app))->toBe($before)
        ->and($master->fresh()->is_revoked)->toBeFalse();
}

test('the dashboard owner can create, rotate and revoke master keys', function () {
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);

    $created = $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys", ['key_type' => 'master_key', 'scopes' => ['records.read']])
        ->assertCreated()
        ->assertJsonPath('data.key.key_type', 'master_key');

    $rotated = $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys/{$created->json('data.key.id')}/regenerate")
        ->assertOk()
        ->assertJsonPath('data.key.key_type', 'master_key');

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys/{$rotated->json('data.key.id')}/revoke")
        ->assertOk();
});

test('a member of the system admin role can create, rotate and revoke master keys', function () {
    $app = kescApp();

    kescAssertManagesMasterKeys(kescSystemAdmin($app), $app);
});

test('a super admin who is not a member can create, rotate and revoke master keys', function () {
    $app = kescApp();

    kescAssertManagesMasterKeys(User::factory()->superAdmin()->create(), $app);
});

test('a custom role holding only keys.manage cannot create, rotate or revoke a master key', function () {
    $app = kescApp();
    $member = kescCustomMember($app, 'kesc-key-admin', [Permission::KeysManage->value => true]);

    kescAssertRefusedMasterKeys($member, $app);
});

test('a custom role holding every permission is still not the system admin role', function () {
    $app = kescApp();
    $member = kescCustomMember($app, 'kesc-everything', Permission::all());

    kescAssertRefusedMasterKeys($member, $app);
});

test('a custom role holding keys.manage still creates, rotates and revokes non-master keys', function () {
    $app = kescApp();
    $member = kescCustomMember($app, 'kesc-key-admin', [Permission::KeysManage->value => true]);
    $rest = kescKey($app, AppKeyType::RestApiKey);
    $admin = kescKey($app, AppKeyType::Admin);

    foreach ([AppKeyType::Admin, AppKeyType::Write, AppKeyType::RestApiKey, AppKeyType::ClientKey] as $type) {
        $this->actingAs($member, 'sanctum')
            ->postJson("/api/apps/{$app->id}/keys", ['key_type' => $type->value])
            ->assertCreated()
            ->assertJsonPath('data.key.key_type', $type->value);
    }

    $rotated = $this->actingAs($member, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys/{$rest->id}/regenerate")
        ->assertOk()
        ->assertJsonPath('data.key.key_type', 'rest_api_key');

    $this->actingAs($member, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys/{$rotated->json('data.key.id')}/revoke")
        ->assertOk();
    $this->actingAs($member, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys/{$admin->id}/revoke")
        ->assertOk();

    expect($rest->fresh()->is_revoked)->toBeTrue()
        ->and($admin->fresh()->is_revoked)->toBeTrue();
});

test('a custom role named Admin is not the system admin role', function () {
    $app = kescApp();
    $member = kescCustomMember($app, 'admins', Permission::all(), 'Admin');

    kescAssertRefusedMasterKeys($member, $app);
});

test('a custom role that takes the admin slug is not the system admin role', function () {
    $app = kescApp();
    // Move the seeded system role off the slug, so a custom role can claim it.
    AppRole::query()->where('app_id', $app->id)->where('slug', 'admin')->update(['slug' => 'system-admin']);
    $member = kescCustomMember($app, 'admin', Permission::all(), 'Admin');

    expect(AppRole::query()->where('app_id', $app->id)->where('slug', 'admin')->firstOrFail()->is_system)->toBeFalse();

    kescAssertRefusedMasterKeys($member, $app);
});

test('a system admin role without keys.manage cannot manage master keys', function () {
    $app = kescApp();
    $role = AppRole::query()->where('app_id', $app->id)->where('slug', 'admin')->firstOrFail();
    $role->update(['permissions' => array_merge($role->permissions, [Permission::KeysManage->value => false])]);
    $member = kescSystemAdmin($app);

    $this->actingAs($member, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys", ['key_type' => 'master_key'])
        ->assertForbidden();

    expect(AppKey::query()->where('app_id', $app->id)->where('key_type', 'master_key')->exists())->toBeFalse();
});

test('the settings page offers master keys only to those who may manage them', function () {
    $app = kescApp();
    $keyAdmin = kescCustomMember($app, 'kesc-key-admin', [Permission::KeysManage->value => true]);

    $ownerCan = kescProps($this->actingAs($app->owner)->get("/apps/{$app->id}/settings")->assertOk())['can'];
    $adminCan = kescProps($this->actingAs(kescSystemAdmin($app))->get("/apps/{$app->id}/settings")->assertOk())['can'];
    $keyAdminCan = kescProps($this->actingAs($keyAdmin)->get("/apps/{$app->id}/settings")->assertOk())['can'];

    expect($ownerCan['manageMasterKeys'])->toBeTrue()
        ->and($adminCan['manageMasterKeys'])->toBeTrue()
        ->and($keyAdminCan['manageKeys'])->toBeTrue()
        ->and($keyAdminCan['manageMasterKeys'])->toBeFalse();
});

test('the system admin identity needs is_system and the admin slug', function () {
    $app = kescApp();
    $system = AppRole::query()->where('app_id', $app->id)->where('slug', 'admin')->firstOrFail();
    $custom = new AppRole(['app_id' => $app->id, 'name' => 'Admin', 'slug' => 'admin', 'is_system' => false]);
    $systemEditor = AppRole::query()->where('app_id', $app->id)->where('slug', 'editor')->firstOrFail();

    expect($system->isSystemAdmin())->toBeTrue()
        ->and($custom->isSystemAdmin())->toBeFalse()
        ->and($systemEditor->isSystemAdmin())->toBeFalse();
});

// ── Lifetime refinements (5.2) ──────────────────────────────

test('an expiring key cannot drop the expiry by sending expires_at null', function (AppKeyType $callerType) {
    $app = kescApp();
    $caller = kescKey($app, $callerType, null, now()->addDay());
    $before = kescCount($app);

    $this->postJson("/api/apps/{$app->id}/keys", [
        'key_type' => 'rest_api_key',
        'expires_at' => null,
    ], kescHeaders($caller))
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN')
        ->assertJsonPath('message', 'This API key expires, so it cannot create a key that outlives it.');

    expect(kescCount($app))->toBe($before);
})->with('kesc privileged key types');

test('an expiring admin key cannot rotate a key that expires after it does', function () {
    $app = kescApp();
    $admin = kescKey($app, AppKeyType::Admin, null, now()->addDay());
    $later = kescKey($app, AppKeyType::RestApiKey, null, now()->addDays(2));
    $before = kescCount($app);

    $this->postJson("/api/apps/{$app->id}/keys/{$later->id}/regenerate", [], kescHeaders($admin))
        ->assertForbidden()
        ->assertJsonPath('message', 'This API key expires, so it cannot rotate a key that outlives it.')
        ->assertJsonMissingPath('data.raw_key');

    expect($later->fresh()->is_revoked)->toBeFalse()
        ->and(kescCount($app))->toBe($before);
});

test('an expiring admin key can rotate a key that expires first, and the copy keeps that expiry', function () {
    $app = kescApp();
    $admin = kescKey($app, AppKeyType::Admin, null, now()->addDay());
    $sooner = kescKey($app, AppKeyType::RestApiKey, null, now()->addHours(12));

    $response = $this->postJson("/api/apps/{$app->id}/keys/{$sooner->id}/regenerate", [], kescHeaders($admin))
        ->assertOk()
        ->assertJsonPath('data.key.key_type', 'rest_api_key');

    $copy = AppKey::query()->findOrFail($response->json('data.key.id'));
    expect($copy->expires_at?->getTimestamp())->toBe($sooner->fresh()->expires_at->getTimestamp());
});

test('an expiring admin key can rotate itself, the copy expiring with it', function () {
    $app = kescApp();
    $admin = kescKey($app, AppKeyType::Admin, null, now()->addDay());

    $response = $this->postJson("/api/apps/{$app->id}/keys/{$admin->id}/regenerate", [], kescHeaders($admin))
        ->assertOk()
        ->assertJsonPath('data.key.key_type', 'admin');

    $copy = AppKey::query()->findOrFail($response->json('data.key.id'));
    expect($copy->expires_at?->getTimestamp())->toBe($admin->fresh()->expires_at->getTimestamp())
        ->and($admin->fresh()->is_revoked)->toBeTrue();
});

test('an expiring master key cannot rotate a master key that does not expire', function () {
    $app = kescApp();
    $master = kescKey($app, AppKeyType::MasterKey, null, now()->addDay());
    $lasting = kescKey($app, AppKeyType::MasterKey);

    $this->postJson("/api/apps/{$app->id}/keys/{$lasting->id}/regenerate", [], kescHeaders($master))
        ->assertForbidden()
        ->assertJsonPath('message', 'This API key expires, so it cannot rotate a key that outlives it.');

    expect($lasting->fresh()->is_revoked)->toBeFalse();
});

test('rotation copies the expiry and ignores any expiry in the request body', function () {
    $app = kescApp();
    $master = kescKey($app, AppKeyType::MasterKey);
    $rest = kescKey($app, AppKeyType::RestApiKey, null, now()->addDay());

    $response = $this->postJson(
        "/api/apps/{$app->id}/keys/{$rest->id}/regenerate",
        ['expires_at' => null],
        kescHeaders($master),
    )->assertOk();

    $copy = AppKey::query()->findOrFail($response->json('data.key.id'));
    expect($copy->expires_at?->getTimestamp())->toBe($rest->fresh()->expires_at->getTimestamp());
});

test('dashboard members have no issuer expiry and create and rotate lasting keys', function () {
    $app = kescApp();
    $member = kescCustomMember($app, 'kesc-key-admin', [Permission::KeysManage->value => true]);

    $created = $this->actingAs($member, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys", ['key_type' => 'rest_api_key'])
        ->assertCreated()
        ->assertJsonPath('data.key.expires_at', null);

    $this->actingAs($member, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys/{$created->json('data.key.id')}/regenerate")
        ->assertOk()
        ->assertJsonPath('data.key.expires_at', null);
});

// ── The rule itself ─────────────────────────────────────────

test('effective capabilities are the type set narrowed by scopes, and a master key ignores scopes', function () {
    $registry = app(AppKeyCapabilityRegistry::class);

    expect($registry->effectiveCapabilities(AppKeyType::Admin, null))
        ->toBe($registry->capabilitiesFor(AppKeyType::Admin))
        ->and($registry->effectiveCapabilities(AppKeyType::Admin, []))
        ->toBe($registry->capabilitiesFor(AppKeyType::Admin))
        ->and($registry->effectiveCapabilities(AppKeyType::Read, ['records.read', 'records.delete']))
        ->toBe(['records.read'])
        ->and($registry->effectiveCapabilities(AppKeyType::MasterKey, ['records.read']))
        ->toBe($registry->capabilitiesFor(AppKeyType::MasterKey))
        ->and($registry->effectiveCapabilities(AppKeyType::ApplicationId, null))
        ->toBe([]);
});
