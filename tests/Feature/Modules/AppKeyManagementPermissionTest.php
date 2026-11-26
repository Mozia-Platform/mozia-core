<?php

use App\Enums\AppKeyType;
use App\Enums\Permission;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppRole;

/*
|--------------------------------------------------------------------------
| Key management is one capability: keys.manage
|--------------------------------------------------------------------------
|
| Listing, generating, rotating and revoking an app's keys are all gated on
| `keys.manage` (AppPolicy::manageKeys). The listing used to answer any member
| (`view`), so a viewer got names, hints and usage over the API that the settings
| page withheld; and the page, given an empty list, offered a "Generate" that the
| API then refused. A member without the capability now gets 403 from every key
| route and a settings payload that says so (`can.manageKeys = false`) and carries
| no key metadata at all.
*/

const KPERM_KEY_NAME = 'Kperm production server';

/** The `data-page` payload Inertia serializes into the document. */
function kpermProps(TestResponse $response): array
{
    preg_match('/data-page="([^"]*)"/', (string) $response->getContent(), $m);

    return json_decode(html_entity_decode($m[1] ?? '{}', ENT_QUOTES), true)['props'] ?? [];
}

/**
 * @param  array<Permission>  $permissions
 */
function kpermMember(App $app, string $slug, array $permissions): User
{
    $member = User::factory()->create();

    AppRole::query()->updateOrCreate(['app_id' => $app->id, 'slug' => $slug], [
        'name' => ucfirst($slug),
        'is_system' => false,
        'permissions' => array_fill_keys(array_map(fn (Permission $p): string => $p->value, $permissions), true),
    ]);
    $app->users()->attach($member->id, ['role' => $slug]);

    return $member;
}

/**
 * An app with an owner and one named secret key whose name and hint must never reach
 * a member without keys.manage.
 *
 * @return array{0: App, 1: User, 2: AppKey}
 */
function kpermFixture(): array
{
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);

    $key = AppKey::factory()->ofType(AppKeyType::RestApiKey)->create([
        'app_id' => $app->id,
        'name' => KPERM_KEY_NAME,
    ]);

    return [$app, $owner, $key];
}

function kpermViewer(App $app): User
{
    $viewer = User::factory()->create();
    // The seeded system role: collections, records, files and analytics read only.
    $app->users()->attach($viewer->id, ['role' => 'viewer']);

    return $viewer;
}

/**
 * Every key route, as the given user, answers $status; the key is left untouched.
 */
function kpermAssertAllKeyRoutes(User $user, App $app, AppKey $key, int $status): void
{
    test()->actingAs($user, 'sanctum')->getJson("/api/apps/{$app->id}/keys")->assertStatus($status);
    test()->actingAs($user, 'sanctum')->getJson("/api/apps/{$app->id}/keys?include_revoked=1")->assertStatus($status);
    test()->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys", ['key_type' => 'client_key'])
        ->assertStatus($status);
    test()->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys/{$key->id}/regenerate")
        ->assertStatus($status);
    test()->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys/{$key->id}/revoke")
        ->assertStatus($status);

    $key->refresh();
    expect($key->is_revoked)->toBeFalse()
        ->and(AppKey::query()->where('app_id', $app->id)->count())->toBe(1);
}

// ── Owner ───────────────────────────────────────────────────

test('the owner can list, generate, rotate and revoke keys', function () {
    [$app, $owner, $key] = kpermFixture();

    $listed = $this->actingAs($owner, 'sanctum')->getJson("/api/apps/{$app->id}/keys")->assertOk();
    expect(collect($listed->json('data'))->pluck('name'))->toContain(KPERM_KEY_NAME);

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys", ['key_type' => 'client_key'])
        ->assertCreated();

    $rotated = $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys/{$key->id}/regenerate")
        ->assertOk();

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys/{$rotated->json('data.key.id')}/revoke")
        ->assertOk();
});

test('the owner gets keys and can.manageKeys on the settings page', function () {
    [$app, $owner] = kpermFixture();

    $props = kpermProps($this->actingAs($owner)->get("/apps/{$app->id}/settings")->assertOk());

    expect($props['can']['manageKeys'] ?? null)->toBeTrue()
        ->and(collect($props['keys']['data'] ?? [])->pluck('name'))->toContain(KPERM_KEY_NAME);
});

// ── Member whose role has keys.manage ───────────────────────

test('a member whose role grants keys.manage can manage keys', function () {
    [$app, , $key] = kpermFixture();
    $keyAdmin = kpermMember($app, 'key-admin', [Permission::KeysManage]);

    $listed = $this->actingAs($keyAdmin, 'sanctum')->getJson("/api/apps/{$app->id}/keys")->assertOk();
    expect(collect($listed->json('data'))->pluck('name'))->toContain(KPERM_KEY_NAME);

    $this->actingAs($keyAdmin, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys", ['key_type' => 'javascript_key'])
        ->assertCreated();

    $rotated = $this->actingAs($keyAdmin, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys/{$key->id}/regenerate")
        ->assertOk();

    $this->actingAs($keyAdmin, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys/{$rotated->json('data.key.id')}/revoke")
        ->assertOk();

    $props = kpermProps($this->actingAs($keyAdmin)->get("/apps/{$app->id}/settings")->assertOk());
    expect($props['can']['manageKeys'])->toBeTrue()
        ->and($props['keys']['data'])->not->toBeEmpty();
});

test('a member with the system admin role can list keys', function () {
    [$app] = kpermFixture();
    $admin = User::factory()->create();
    $app->users()->attach($admin->id, ['role' => 'admin']);

    $this->actingAs($admin, 'sanctum')->getJson("/api/apps/{$app->id}/keys")->assertOk();
});

// ── Member without keys.manage ─────────────────────────────

test('a viewer is refused every key route, including the listing', function () {
    [$app, , $key] = kpermFixture();

    kpermAssertAllKeyRoutes(kpermViewer($app), $app, $key, 403);
});

test('an editor is refused the key listing', function () {
    [$app, , $key] = kpermFixture();
    $editor = User::factory()->create();
    $app->users()->attach($editor->id, ['role' => 'editor']);

    kpermAssertAllKeyRoutes($editor, $app, $key, 403);
});

test('a member holding every other permission but keys.manage is refused', function () {
    [$app, , $key] = kpermFixture();
    $everythingElse = array_values(array_filter(
        Permission::cases(),
        fn (Permission $p): bool => $p !== Permission::KeysManage,
    ));

    kpermAssertAllKeyRoutes(kpermMember($app, 'almost-admin', $everythingElse), $app, $key, 403);
});

test('the key listing refused to a viewer carries no key metadata', function () {
    [$app, , $key] = kpermFixture();

    $body = (string) $this->actingAs(kpermViewer($app), 'sanctum')
        ->getJson("/api/apps/{$app->id}/keys")
        ->assertForbidden()
        ->getContent();

    expect($body)->not->toContain(KPERM_KEY_NAME)
        ->and($body)->not->toContain((string) $key->key_hint);
});

test('a viewer gets the settings page without keys and with can.manageKeys false', function () {
    [$app, , $key] = kpermFixture();

    $response = $this->actingAs(kpermViewer($app))->get("/apps/{$app->id}/settings")->assertOk();
    $props = kpermProps($response);
    $html = (string) $response->getContent();

    expect($props['can']['manageKeys'] ?? null)->toBeFalse()
        ->and($props['keys']['data'] ?? $props['keys'] ?? [])->toBeEmpty()
        ->and($html)->not->toContain(KPERM_KEY_NAME)
        ->and($html)->not->toContain((string) $key->key_hint);
});

// ── Member of another app ───────────────────────────────────

test('a member of another app is refused every key route', function () {
    [$app, , $key] = kpermFixture();

    // Admin of their own app, with keys.manage there, and no membership here.
    $outsider = User::factory()->create();
    $otherApp = App::factory()->create(['owner_id' => $outsider->id]);
    $otherApp->users()->attach($outsider->id, ['role' => 'admin']);

    kpermAssertAllKeyRoutes($outsider, $app, $key, 403);

    $this->actingAs($outsider)->get("/apps/{$app->id}/settings")->assertForbidden();
});

test('a key cannot be rotated or revoked through another app the caller manages', function () {
    [$app, , $key] = kpermFixture();
    [$otherApp, $otherOwner] = kpermFixture();

    $this->actingAs($otherOwner, 'sanctum')
        ->postJson("/api/apps/{$otherApp->id}/keys/{$key->id}/regenerate")
        ->assertNotFound();
    $this->actingAs($otherOwner, 'sanctum')
        ->postJson("/api/apps/{$otherApp->id}/keys/{$key->id}/revoke")
        ->assertNotFound();

    expect($key->refresh()->is_revoked)->toBeFalse();
});

// ── Unauthenticated ─────────────────────────────────────────

test('an unauthenticated request is refused every key route', function () {
    [$app, , $key] = kpermFixture();

    $this->getJson("/api/apps/{$app->id}/keys")->assertUnauthorized();
    $this->postJson("/api/apps/{$app->id}/keys", ['key_type' => 'client_key'])->assertUnauthorized();
    $this->postJson("/api/apps/{$app->id}/keys/{$key->id}/regenerate")->assertUnauthorized();
    $this->postJson("/api/apps/{$app->id}/keys/{$key->id}/revoke")->assertUnauthorized();

    $this->get("/apps/{$app->id}/settings")->assertRedirect();

    expect($key->refresh()->is_revoked)->toBeFalse();
});

// ── Key principals: decided by the key type's capability, unchanged ──

test('a master key can still list keys; a REST or client key cannot', function () {
    [$app] = kpermFixture();
    $master = AppKey::factory()->ofType(AppKeyType::MasterKey)->create(['app_id' => $app->id]);
    $rest = AppKey::factory()->ofType(AppKeyType::RestApiKey)->create(['app_id' => $app->id]);
    $client = AppKey::factory()->ofType(AppKeyType::ClientKey)->create(['app_id' => $app->id]);

    $this->withHeaders(['X-Mozia-Api-Key' => $master->rawKey])
        ->getJson("/api/apps/{$app->id}/keys")
        ->assertOk();

    $this->withHeaders(['X-Mozia-Api-Key' => $rest->rawKey])
        ->getJson("/api/apps/{$app->id}/keys")
        ->assertForbidden();

    $this->withHeaders(['X-Mozia-Api-Key' => $client->rawKey])
        ->getJson("/api/apps/{$app->id}/keys")
        ->assertForbidden();
});

// ── Public key descriptions ─────────────────────────────────

test('the three public key types are described as interchangeable public keys', function () {
    foreach ([AppKeyType::ClientKey, AppKeyType::JavascriptKey, AppKeyType::DotnetKey] as $type) {
        expect($type->description())->toStartWith('Public key for')
            ->and($type->description())->not->toContain('iOS');
    }
});
