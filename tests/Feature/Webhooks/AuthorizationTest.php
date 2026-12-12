<?php

/*
 * Webhooks §17 authorization: the privileged management API is reachable only by a server key that
 * holds the capability or a dashboard member whose role holds the permission. Public/client keys and
 * non-members never manage webhooks or read delivery history, and a cross-app id is not found.
 *
 * This is the fix for the past AppContext-null bypass: dashboard sessions are gated by the App
 * policy in the controller, reading the principal from the request attribute (these routes do not
 * run ResolveAppContext, so an AppContext-keyed gate would silently never fire).
 *
 * WRITTEN under the static-checks-only phase (no local suite execution); verified with php -l.
 */

use App\Enums\AppKeyType;
use App\Enums\Permission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Webhooks\Support\WebhookTestSupport as S;

uses(RefreshDatabase::class);

beforeEach(fn () => S::bindFakeTransport());

$validPayload = ['url' => 'https://example.com/hook', 'events' => ['record.created']];

it('rejects a public/client key from managing or reading webhooks', function () use ($validPayload) {
    [, $app] = S::ownedApp();
    $key = S::apiKey($app, AppKeyType::JavascriptKey);
    $headers = ['X-Mozia-Api-Key' => $key, 'Accept' => 'application/json'];

    $this->postJson("/api/apps/{$app->id}/webhooks", $validPayload, $headers)->assertForbidden();
    $this->getJson("/api/apps/{$app->id}/webhooks", $headers)->assertForbidden();
});

it('rejects a non-member dashboard user (app-user-style outsider) entirely', function () {
    [, $app] = S::ownedApp();
    $outsider = User::factory()->create(); // not attached to the app

    $this->actingAs($outsider, 'sanctum')
        ->getJson("/api/apps/{$app->id}/webhooks")
        ->assertForbidden();
});

it('forbids a dashboard member without webhooks.manage from creating', function () use ($validPayload) {
    [, $app] = S::ownedApp();
    $member = S::member($app, [Permission::WebhooksRead]); // can read, not manage

    $this->actingAs($member, 'sanctum')
        ->postJson("/api/apps/{$app->id}/webhooks", $validPayload)
        ->assertForbidden();
});

it('forbids a dashboard member without webhooks.read from listing', function () {
    [, $app] = S::ownedApp();
    $member = S::member($app, [Permission::WebhooksManage]); // can manage, not read

    $this->actingAs($member, 'sanctum')
        ->getJson("/api/apps/{$app->id}/webhooks")
        ->assertForbidden();
});

it('allows a dashboard member with webhooks.manage to create', function () use ($validPayload) {
    [, $app] = S::ownedApp();
    $member = S::member($app, [Permission::WebhooksManage, Permission::WebhooksRead]);

    $this->actingAs($member, 'sanctum')
        ->postJson("/api/apps/{$app->id}/webhooks", $validPayload)
        ->assertCreated();
});

it('allows a server REST key holding the webhooks.manage capability to create', function () use ($validPayload) {
    [, $app] = S::ownedApp();
    $key = S::apiKey($app, AppKeyType::RestApiKey);

    $this->postJson("/api/apps/{$app->id}/webhooks", $validPayload, [
        'X-Mozia-Api-Key' => $key, 'Accept' => 'application/json',
    ])->assertCreated();
});

it('lets a read-only key list but not create', function () use ($validPayload) {
    [, $app] = S::ownedApp();
    $key = S::apiKey($app, AppKeyType::Read);
    $headers = ['X-Mozia-Api-Key' => $key, 'Accept' => 'application/json'];

    $this->getJson("/api/apps/{$app->id}/webhooks", $headers)->assertOk();
    $this->postJson("/api/apps/{$app->id}/webhooks", $validPayload, $headers)->assertForbidden();
});

it('treats another app\'s webhook id as not found (cross-app isolation)', function () {
    [$owner, $app] = S::ownedApp();
    [, $other] = S::ownedApp();
    $foreign = S::subscription($other);

    $this->actingAs($owner, 'sanctum')
        ->getJson("/api/apps/{$app->id}/webhooks/{$foreign->id}")
        ->assertNotFound();
});
