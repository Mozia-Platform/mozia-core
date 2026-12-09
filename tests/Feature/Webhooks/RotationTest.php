<?php

/*
 * Webhooks §17 secret rotation: rotating mints a new plaintext secret and bumps secret_version,
 * leaving the subscription otherwise unchanged. WRITTEN under static-checks-only; verified php -l.
 */

use App\Models\WebhookSubscription;
use App\Services\Webhooks\Subscription\WebhookSubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Webhooks\Support\WebhookTestSupport as S;

uses(RefreshDatabase::class);

beforeEach(fn () => S::bindFakeTransport());

it('rotates the secret and bumps the version', function () {
    [$owner, $app] = S::ownedApp();
    $sub = S::subscription($app, [], 'original-secret-value');

    expect(WebhookSubscriptionService::plaintextSecret($sub))->toBe('original-secret-value')
        ->and((int) $sub->secret_version)->toBe(1);

    $res = $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/webhooks/{$sub->id}/rotate-secret")
        ->assertOk();

    $newSecret = $res->json('data.signing_secret');

    $fresh = WebhookSubscription::findOrFail($sub->id);
    expect((int) $fresh->secret_version)->toBe(2)
        ->and(WebhookSubscriptionService::plaintextSecret($fresh))->toBe($newSecret)
        ->and($newSecret)->not->toBe('original-secret-value')
        // Non-secret fields are untouched by a rotation.
        ->and($fresh->url)->toBe($sub->url)
        ->and($fresh->events)->toBe($sub->events);
});

it('generates a 64-hex secret and persists it encrypted (not in plaintext columns)', function () {
    [, $app] = S::ownedApp();
    $sub = S::subscription($app);

    $result = app(WebhookSubscriptionService::class)->rotateSecret($sub);

    expect($result['signing_secret'])->toMatch('/^[0-9a-f]{64}$/');

    // The raw secret must not be readable from the stored (encrypted) column value.
    $raw = \Illuminate\Support\Facades\DB::table('webhook_subscriptions')
        ->where('id', $sub->id)->value('signing_secret');
    expect(str_contains((string) $raw, $result['signing_secret']))->toBeFalse();
});
