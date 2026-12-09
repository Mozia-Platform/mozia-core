<?php

/*
 * Webhooks §17 secret redaction: the signing secret is revealed exactly once — in the store and
 * rotate-secret responses — and never appears in any read endpoint, delivery history, or Inertia
 * page prop. WRITTEN under static-checks-only; verified with php -l.
 */

use App\Services\Webhooks\WebhookDeliveryStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Webhooks\Support\WebhookTestSupport as S;

uses(RefreshDatabase::class);

beforeEach(fn () => S::bindFakeTransport());

it('reveals the signing secret once at creation', function () {
    [$owner, $app] = S::ownedApp();

    $res = $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/webhooks", [
            'url' => 'https://example.com/hook',
            'events' => ['record.created'],
        ])
        ->assertCreated()
        ->assertJsonPath('data.subscription.enabled', true);

    $secret = $res->json('data.signing_secret');
    expect($secret)->toBeString()->and(strlen($secret))->toBe(64);
    // safeMetadata never carries the secret, even in the create response.
    expect($res->json('data.subscription.signing_secret'))->toBeNull();
});

it('never returns the signing secret from reads, history or page props', function () {
    [$owner, $app] = S::ownedApp();
    $secret = 'deadbeefdeadbeefdeadbeefdeadbeefdeadbeefdeadbeefdeadbeefdeadbeef0';
    $sub = S::subscription($app, [], $secret);
    S::delivery($app, $sub, WebhookDeliveryStatus::Failed);

    $index = $this->actingAs($owner, 'sanctum')->getJson("/api/apps/{$app->id}/webhooks")->assertOk();
    $show = $this->actingAs($owner, 'sanctum')->getJson("/api/apps/{$app->id}/webhooks/{$sub->id}")->assertOk();
    $deliveries = $this->actingAs($owner, 'sanctum')->getJson("/api/apps/{$app->id}/webhooks/{$sub->id}/deliveries")->assertOk();

    foreach ([$index, $show, $deliveries] as $res) {
        expect(str_contains($res->getContent(), $secret))->toBeFalse()
            ->and(str_contains($res->getContent(), 'signing_secret'))->toBeFalse();
    }

    $this->withoutVite()->actingAs($owner)->get("/apps/{$app->id}/webhooks")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('apps/webhooks/index')
            ->where('can.manage', true)
            ->where('can.read', true)
            ->has('subscriptions.0', fn (AssertableInertia $row) => $row
                ->where('id', $sub->id)
                ->hasAll(['url', 'events', 'enabled', 'secret_version'])
                ->missing('signing_secret')
                ->etc()));

    // And the secret value never appears anywhere in the rendered page payload.
    $page = $this->withoutVite()->actingAs($owner)->get("/apps/{$app->id}/webhooks");
    expect(str_contains($page->getContent(), $secret))->toBeFalse();
});

it('reveals a new secret once on rotation', function () {
    [$owner, $app] = S::ownedApp();
    $sub = S::subscription($app, [], 'oldsecret');

    $res = $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/webhooks/{$sub->id}/rotate-secret")
        ->assertOk();

    expect($res->json('data.signing_secret'))->toBeString()
        ->and(strlen($res->json('data.signing_secret')))->toBe(64);
});
