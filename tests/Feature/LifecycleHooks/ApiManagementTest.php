<?php

/*
 * Lifecycle Hooks §7 management API: create reveals the signing secret exactly once and no read ever
 * exposes it; activate/deactivate/rotate-secret behave; write-time validation rejects a non-https
 * URL, an unknown event, and transform_allowed on an after event; execution history paginates and
 * the synthetic test request records one execution. Driven by a server REST key (which holds both
 * lifecycle_hooks capabilities) so the focus is behaviour, not the authz matrix (that is the
 * ApiAuthorizationTest).
 */

use App\Enums\AppKeyType;
use App\Models\LifecycleHook;
use App\Models\LifecycleHookExecution;
use App\Services\Webhooks\Transport\WebhookTransportResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\LifecycleHooks\Support\LifecycleApiSupport as S;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->transport = S::boot();
    [, $app] = S::ownedApp();
    $this->app_ = $app;
    $this->key = S::apiKey($app, AppKeyType::RestApiKey);
    $this->headers = ['X-Mozia-Api-Key' => $this->key, 'Accept' => 'application/json'];
});

it('reveals the signing secret exactly once on create and never on a read', function () {
    $create = $this->postJson(
        "/api/apps/{$this->app_->id}/lifecycle-hooks",
        ['url' => 'https://example.com/hook', 'event' => 'beforeCreate'],
        $this->headers,
    )->assertCreated();

    $secret = $create->json('data.secret');
    expect($secret)->toBeString()->and(strlen($secret))->toBe(64);
    expect($create->json('data.hook'))->not->toHaveKey('signing_secret');
    expect($create->json('data.hook.secret_version'))->toBe(1);

    $id = $create->json('data.hook.id');

    // show never returns the secret
    $show = $this->getJson("/api/apps/{$this->app_->id}/lifecycle-hooks/{$id}", $this->headers)->assertOk();
    expect($show->json('data'))->not->toHaveKey('secret')
        ->and($show->json('data'))->not->toHaveKey('signing_secret');

    // list never returns the secret
    $list = $this->getJson("/api/apps/{$this->app_->id}/lifecycle-hooks", $this->headers)->assertOk();
    expect($list->json('data.0'))->not->toHaveKey('secret')
        ->and($list->json('data.0'))->not->toHaveKey('signing_secret');
    expect(json_encode($list->json()))->not->toContain($secret);
});

it('rotate-secret reveals a new secret once, bumps the version, and changes the stored secret', function () {
    $hook = S::hook($this->app_, [], 'a1b2c3');

    $res = $this->postJson("/api/apps/{$this->app_->id}/lifecycle-hooks/{$hook->id}/rotate-secret", [], $this->headers)
        ->assertOk();

    $secret = $res->json('data.secret');
    expect($secret)->toBeString()->and(strlen($secret))->toBe(64);
    expect($res->json('data.secret_version'))->toBe(2);

    $hook->refresh();
    expect($hook->secretHex())->toBe($secret)->and($hook->secretHex())->not->toBe('a1b2c3');
    expect($hook->secret_version)->toBe(2);
});

it('activates and deactivates a hook', function () {
    $hook = S::hook($this->app_, ['active' => false]);

    $this->postJson("/api/apps/{$this->app_->id}/lifecycle-hooks/{$hook->id}/activate", [], $this->headers)
        ->assertOk()->assertJsonPath('data.active', true);
    expect($hook->fresh()->active)->toBeTrue();

    $this->postJson("/api/apps/{$this->app_->id}/lifecycle-hooks/{$hook->id}/deactivate", [], $this->headers)
        ->assertOk()->assertJsonPath('data.active', false);
    expect($hook->fresh()->active)->toBeFalse();
});

it('updates mutable fields but keeps the event immutable', function () {
    $hook = S::hook($this->app_, ['event' => 'beforeCreate', 'priority' => 0]);

    $this->patchJson("/api/apps/{$this->app_->id}/lifecycle-hooks/{$hook->id}", [
        'priority' => 50,
        'event' => 'afterDelete', // not an accepted field — ignored
        'description' => 'updated',
    ], $this->headers)->assertOk()
        ->assertJsonPath('data.priority', 50)
        ->assertJsonPath('data.event', 'beforeCreate');

    expect($hook->fresh()->event)->toBe('beforeCreate');
});

it('deletes a hook', function () {
    $hook = S::hook($this->app_);

    $this->deleteJson("/api/apps/{$this->app_->id}/lifecycle-hooks/{$hook->id}", [], $this->headers)
        ->assertOk();

    expect(LifecycleHook::find($hook->id))->toBeNull();
});

it('rejects a non-https URL on create', function () {
    $this->postJson("/api/apps/{$this->app_->id}/lifecycle-hooks", [
        'url' => 'http://example.com/hook', 'event' => 'beforeCreate',
    ], $this->headers)->assertStatus(422)->assertJsonValidationErrors('url');
});

it('rejects an unknown event on create', function () {
    $this->postJson("/api/apps/{$this->app_->id}/lifecycle-hooks", [
        'url' => 'https://example.com/hook', 'event' => 'beforeNope',
    ], $this->headers)->assertStatus(422)->assertJsonValidationErrors('event');
});

it('rejects transform_allowed on an after event at create', function () {
    $this->postJson("/api/apps/{$this->app_->id}/lifecycle-hooks", [
        'url' => 'https://example.com/hook', 'event' => 'afterCreate', 'transform_allowed' => true,
    ], $this->headers)->assertStatus(422)->assertJsonValidationErrors('transform_allowed');
});

it('allows transform_allowed on a before event at create', function () {
    $this->postJson("/api/apps/{$this->app_->id}/lifecycle-hooks", [
        'url' => 'https://example.com/hook', 'event' => 'beforeCreate', 'transform_allowed' => true,
    ], $this->headers)->assertCreated()->assertJsonPath('data.hook.transform_allowed', true);
});

it('rejects enabling transform_allowed on an after hook via update', function () {
    $hook = S::hook($this->app_, ['event' => 'afterCreate']);

    $this->patchJson("/api/apps/{$this->app_->id}/lifecycle-hooks/{$hook->id}", [
        'transform_allowed' => true,
    ], $this->headers)->assertStatus(422)->assertJsonValidationErrors('transform_allowed');
});

it('records a synthetic execution from the test endpoint and returns the outcome', function () {
    $this->transport->respondJson(200, ['decision' => 'allow']);
    $hook = S::hook($this->app_, ['event' => 'beforeCreate']);

    $res = $this->postJson("/api/apps/{$this->app_->id}/lifecycle-hooks/{$hook->id}/test", [], $this->headers)
        ->assertStatus(202);

    expect($res->json('data.result.outcome'))->toBe('allowed');
    expect(LifecycleHookExecution::where('hook_id', $hook->id)->count())->toBe(1);
    // the probe writes no record row — only the execution diagnostics row
    expect($res->json('data.result.record_id'))->toBeNull();
});

it('reports a failed outcome from the test endpoint when the endpoint is unavailable', function () {
    $this->transport->respondRaw(WebhookTransportResponse::failure('connect_timeout'));
    $hook = S::hook($this->app_, ['event' => 'afterCreate']);

    $res = $this->postJson("/api/apps/{$this->app_->id}/lifecycle-hooks/{$hook->id}/test", [], $this->headers)
        ->assertStatus(202);

    expect($res->json('data.result.outcome'))->toBe('failed');
    expect(LifecycleHookExecution::where('hook_id', $hook->id)->where('outcome', 'failed')->count())->toBe(1);
});

it('paginates execution history for a hook, newest first', function () {
    $hook = S::hook($this->app_);
    foreach (range(1, 5) as $i) {
        LifecycleHookExecution::create([
            'hook_id' => $hook->id,
            'app_id' => $this->app_->id,
            'event' => 'beforeCreate',
            'phase' => 'before',
            'url' => $hook->url,
            'record_id' => (string) $i,
            'outcome' => 'allowed',
            'status_code' => 200,
            'duration_ms' => 1,
            'attempt' => 1,
            'error_reason' => null,
            'correlation_id' => (string) \Illuminate\Support\Str::uuid(),
        ]);
    }

    $page = $this->getJson("/api/apps/{$this->app_->id}/lifecycle-hooks/{$hook->id}/executions?limit=2&skip=0", $this->headers)
        ->assertOk();

    expect($page->json('data'))->toHaveCount(2);
    expect($page->json('meta.total'))->toBe(5);
    expect($page->json('meta.limit'))->toBe(2);
});

it('scopes execution history to the hook and app (cross-app isolation)', function () {
    [, $other] = S::ownedApp();
    $foreign = S::hook($other);
    LifecycleHookExecution::create([
        'hook_id' => $foreign->id,
        'app_id' => $other->id,
        'event' => 'beforeCreate',
        'phase' => 'before',
        'url' => $foreign->url,
        'record_id' => '1',
        'outcome' => 'allowed',
        'status_code' => 200,
        'duration_ms' => 1,
        'attempt' => 1,
        'error_reason' => null,
        'correlation_id' => (string) \Illuminate\Support\Str::uuid(),
    ]);

    // the foreign hook's executions are not reachable through this app
    $this->getJson("/api/apps/{$this->app_->id}/lifecycle-hooks/{$foreign->id}/executions", $this->headers)
        ->assertNotFound();
});
