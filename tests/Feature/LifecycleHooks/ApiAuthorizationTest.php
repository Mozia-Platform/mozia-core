<?php

/*
 * Lifecycle Hooks §7/§9 authorization: the privileged management API is reachable only by a server
 * key that holds the capability or a dashboard member whose role holds the permission. Public/client
 * keys and non-members never manage hooks or read execution history, and a cross-app id is not found.
 *
 * Mirrors the webhooks AuthorizationTest, including the AppContext-null fix: dashboard sessions are
 * gated by the App policy in the controller, reading the principal from the request attribute (these
 * routes do not run ResolveAppContext, so an AppContext-keyed gate would silently never fire).
 */

use App\Enums\AppKeyType;
use App\Enums\Permission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\LifecycleHooks\Support\LifecycleApiSupport as S;

uses(RefreshDatabase::class);

beforeEach(fn () => S::boot());

$validPayload = ['url' => 'https://example.com/hook', 'event' => 'beforeCreate'];

it('rejects a public/client key from managing or reading lifecycle hooks', function () use ($validPayload) {
    [, $app] = S::ownedApp();
    $key = S::apiKey($app, AppKeyType::JavascriptKey);
    $headers = ['X-Mozia-Api-Key' => $key, 'Accept' => 'application/json'];

    $this->postJson("/api/apps/{$app->id}/lifecycle-hooks", $validPayload, $headers)->assertForbidden();
    $this->getJson("/api/apps/{$app->id}/lifecycle-hooks", $headers)->assertForbidden();
});

it('rejects an anonymous request with 401', function () use ($validPayload) {
    [, $app] = S::ownedApp();

    $this->postJson("/api/apps/{$app->id}/lifecycle-hooks", $validPayload, ['Accept' => 'application/json'])
        ->assertUnauthorized();
});

it('rejects a non-member dashboard user entirely', function () {
    [, $app] = S::ownedApp();
    $outsider = User::factory()->create(); // not attached to the app

    $this->actingAs($outsider, 'sanctum')
        ->getJson("/api/apps/{$app->id}/lifecycle-hooks")
        ->assertForbidden();
});

it('forbids a dashboard member without lifecycle_hooks.manage from creating', function () use ($validPayload) {
    [, $app] = S::ownedApp();
    $member = S::member($app, [Permission::LifecycleHooksRead]); // can read, not manage

    $this->actingAs($member, 'sanctum')
        ->postJson("/api/apps/{$app->id}/lifecycle-hooks", $validPayload)
        ->assertForbidden();
});

it('forbids a dashboard member without lifecycle_hooks.read from listing', function () {
    [, $app] = S::ownedApp();
    $member = S::member($app, [Permission::LifecycleHooksManage]); // can manage, not read

    $this->actingAs($member, 'sanctum')
        ->getJson("/api/apps/{$app->id}/lifecycle-hooks")
        ->assertForbidden();
});

it('allows a dashboard member with lifecycle_hooks.manage to create', function () use ($validPayload) {
    [, $app] = S::ownedApp();
    $member = S::member($app, [Permission::LifecycleHooksManage, Permission::LifecycleHooksRead]);

    $this->actingAs($member, 'sanctum')
        ->postJson("/api/apps/{$app->id}/lifecycle-hooks", $validPayload)
        ->assertCreated();
});

it('allows a server REST key holding the lifecycle_hooks.manage capability to create', function () use ($validPayload) {
    [, $app] = S::ownedApp();
    $key = S::apiKey($app, AppKeyType::RestApiKey);

    $this->postJson("/api/apps/{$app->id}/lifecycle-hooks", $validPayload, [
        'X-Mozia-Api-Key' => $key, 'Accept' => 'application/json',
    ])->assertCreated();
});

it('lets a read-only key list but not create', function () use ($validPayload) {
    [, $app] = S::ownedApp();
    $key = S::apiKey($app, AppKeyType::Read);
    $headers = ['X-Mozia-Api-Key' => $key, 'Accept' => 'application/json'];

    $this->getJson("/api/apps/{$app->id}/lifecycle-hooks", $headers)->assertOk();
    $this->postJson("/api/apps/{$app->id}/lifecycle-hooks", $validPayload, $headers)->assertForbidden();
});

it('treats another app\'s hook id as not found (cross-app isolation)', function () {
    [$owner, $app] = S::ownedApp();
    [, $other] = S::ownedApp();
    $foreign = S::hook($other);

    $this->actingAs($owner, 'sanctum')
        ->getJson("/api/apps/{$app->id}/lifecycle-hooks/{$foreign->id}")
        ->assertNotFound();
});

it('cannot manage another app\'s hook through the first app (cross-app isolation)', function () {
    [$owner, $app] = S::ownedApp();
    [, $other] = S::ownedApp();
    $foreign = S::hook($other);

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/lifecycle-hooks/{$foreign->id}/deactivate")
        ->assertNotFound();

    expect($foreign->fresh()->active)->toBeTrue();
});
