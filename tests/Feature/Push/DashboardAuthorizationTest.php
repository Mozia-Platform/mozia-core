<?php

/*
 * Phase B1 §5/§6 Dashboard authorization + privacy tests: push permissions are enforced on the
 * server for dashboard (session) principals, not just hidden in the UI; device tokens are masked;
 * provider credentials are never returned; cross-app ids are not found.
 *
 * WRITTEN, NOT EXECUTED (static-checks-only phase).
 */

use App\Enums\Permission;
use App\Models\Notification;
use App\Models\PushProviderConfig;
use App\Models\User;
use App\Services\Push\PushProviderConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\Fluent\AssertableJson;
use Inertia\Testing\AssertableInertia;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppRole;
use Modules\Apps\app\Models\Installation;

uses(RefreshDatabase::class);

/** A dashboard member of $app whose role grants exactly $permissions. */
function pushMember(App $app, array $permissions): User
{
    $member = User::factory()->create();
    AppRole::query()->updateOrCreate(['app_id' => $app->id, 'slug' => 'push-role'], [
        'name' => 'Push role',
        'is_system' => false,
        'permissions' => array_fill_keys(array_map(fn (Permission $p): string => $p->value, $permissions), true),
    ]);
    $app->users()->attach($member->id, ['role' => 'push-role']);

    return $member;
}

function ownedApp(): array
{
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);

    return [$owner, $app];
}

it('renders the push page with per-ability can flags and masked tokens', function () {
    [$owner, $app] = ownedApp();
    Installation::factory()->create([
        'app_id' => $app->id, 'device_token' => 'supersecrettoken_ABCDEF', 'device_type' => 'ios', 'push_type' => 'apns',
    ]);

    $this->withoutVite()->actingAs($owner)->get("/apps/{$app->id}/push")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('apps/push/index')
            ->where('can.sendPush', true)
            ->where('can.manageProviders', true)
            ->where('can.viewPush', true)
            // The raw token is never serialized; only a short suffix is.
            ->where('installations.data.0.device_token_suffix', 'ABCDEF')
            ->missing('installations.data.0.device_token'));
});

it('forbids a dashboard member without push.send from sending', function () {
    [, $app] = ownedApp();
    $member = pushMember($app, [Permission::InstallationsRead]); // can see devices, cannot send

    $this->actingAs($member, 'sanctum')
        ->postJson("/api/apps/{$app->id}/push/send", ['title' => 'Hi', 'body' => 'There'])
        ->assertForbidden();
});

it('forbids a dashboard member without push.read from viewing history', function () {
    [, $app] = ownedApp();
    $member = pushMember($app, [Permission::PushSend]); // can send, not read history

    $this->actingAs($member, 'sanctum')
        ->getJson("/api/apps/{$app->id}/push/notifications")
        ->assertForbidden();
});

it('forbids a dashboard member without push.read from viewing one notification', function () {
    [, $app] = ownedApp();
    $member = pushMember($app, [Permission::PushSend]); // can send, not read
    $n = Notification::query()->create(['app_id' => $app->id, 'title' => 'T', 'body' => 'B', 'target' => ['mode' => 'all'], 'status' => 'queued']);

    $this->actingAs($member, 'sanctum')
        ->getJson("/api/apps/{$app->id}/push/notifications/{$n->id}")
        ->assertForbidden();
});

it('forbids a dashboard member without push.send from cancelling a notification', function () {
    [, $app] = ownedApp();
    $member = pushMember($app, [Permission::PushRead]); // can read history, not mutate
    $n = Notification::query()->create(['app_id' => $app->id, 'title' => 'T', 'body' => 'B', 'target' => ['mode' => 'all'], 'status' => 'queued']);

    $this->actingAs($member, 'sanctum')
        ->deleteJson("/api/apps/{$app->id}/push/notifications/{$n->id}")
        ->assertForbidden();
});

it('forbids a dashboard member without app.update from managing providers', function () {
    [, $app] = ownedApp();
    $member = pushMember($app, [Permission::PushSend, Permission::PushRead]);

    $this->actingAs($member, 'sanctum')
        ->getJson("/api/apps/{$app->id}/push/providers")
        ->assertForbidden();
});

it('never returns provider credentials, only presence + metadata', function () {
    [$owner, $app] = ownedApp();
    app(PushProviderConfigService::class)->put($app, 'apns', 'production',
        ['p8_key' => "-----BEGIN PRIVATE KEY-----\nSECRETP8\n-----END PRIVATE KEY-----"],
        ['team_id' => 'T1', 'key_id' => 'K1', 'bundle_id' => 'com.x']);

    $res = $this->actingAs($owner, 'sanctum')->getJson("/api/apps/{$app->id}/push/providers")->assertOk();

    expect(str_contains($res->getContent(), 'SECRETP8'))->toBeFalse()
        ->and(str_contains($res->getContent(), 'p8_key'))->toBeFalse();
    $res->assertJson(fn (AssertableJson $json) => $json
        ->where('success', true)
        ->has('data.0', fn (AssertableJson $row) => $row
            ->where('provider', 'apns')
            ->where('configured', true)
            ->hasAll(['enabled', 'metadata', 'environment', 'version', 'validated_at', 'id'])
            ->etc())
        ->etc());
});

it('treats another app\'s provider config id as not found (cross-app isolation)', function () {
    [$owner, $app] = ownedApp();
    [, $other] = ownedApp();
    $foreign = app(PushProviderConfigService::class)->put($other, 'apns', 'production',
        ['p8_key' => 'x'], ['team_id' => 'T', 'key_id' => 'K', 'bundle_id' => 'com.y']);

    $this->actingAs($owner, 'sanctum')
        ->deleteJson("/api/apps/{$app->id}/push/providers/{$foreign->id}")
        ->assertNotFound();

    expect(PushProviderConfig::whereKey($foreign->id)->exists())->toBeTrue();
});

it('returns 501 when the targeted app has no enabled provider', function () {
    [$owner, $app] = ownedApp();
    Installation::factory()->create([
        'app_id' => $app->id, 'device_token' => 't', 'device_type' => 'android', 'push_type' => 'fcm',
    ]);

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/push/send", ['title' => 'Hi', 'body' => 'There', 'broadcast' => true])
        ->assertStatus(501)
        ->assertJsonPath('code', 'PUSH_UNAVAILABLE');
});
