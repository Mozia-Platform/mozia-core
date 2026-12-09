<?php

/*
 * Webhooks §17 manual retry eligibility: only a Failed (terminal, non-delivered) delivery can be
 * re-queued; a Delivered or in-flight delivery cannot. A successful retry resets the delivery to
 * Queued and dispatches the delivery job. WRITTEN under static-checks-only; verified php -l.
 *
 * The delivery worker (App\Jobs\SendWebhookDeliveryJob) is owned by the delivery agent; these tests
 * fake the bus so they assert the dispatch without running or requiring the concrete job.
 */

use App\Jobs\SendWebhookDeliveryJob;
use App\Models\WebhookDelivery;
use App\Services\Webhooks\WebhookDeliveryStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\Feature\Webhooks\Support\WebhookTestSupport as S;

uses(RefreshDatabase::class);

beforeEach(fn () => S::bindFakeTransport());

it('cannot retry a delivered delivery', function () {
    Bus::fake();
    [$owner, $app] = S::ownedApp();
    $sub = S::subscription($app);
    $delivery = S::delivery($app, $sub, WebhookDeliveryStatus::Delivered);

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/webhooks/{$sub->id}/deliveries/{$delivery->id}/retry")
        ->assertStatus(409);

    Bus::assertNotDispatched(SendWebhookDeliveryJob::class);
    expect(WebhookDelivery::find($delivery->id)->status)->toBe(WebhookDeliveryStatus::Delivered);
});

it('cannot retry an in-flight (queued) delivery', function () {
    Bus::fake();
    [$owner, $app] = S::ownedApp();
    $sub = S::subscription($app);
    $delivery = S::delivery($app, $sub, WebhookDeliveryStatus::Queued);

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/webhooks/{$sub->id}/deliveries/{$delivery->id}/retry")
        ->assertStatus(409);

    Bus::assertNotDispatched(SendWebhookDeliveryJob::class);
});

it('re-queues a failed delivery and dispatches the delivery job', function () {
    Bus::fake();
    [$owner, $app] = S::ownedApp();
    $sub = S::subscription($app);
    $delivery = S::delivery($app, $sub, WebhookDeliveryStatus::Failed);

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/webhooks/{$sub->id}/deliveries/{$delivery->id}/retry")
        ->assertOk();

    $fresh = WebhookDelivery::find($delivery->id);
    expect($fresh->status)->toBe(WebhookDeliveryStatus::Queued)
        ->and($fresh->next_attempt_at)->not->toBeNull()
        ->and($fresh->claimed_at)->toBeNull();

    // The delivery job is dispatched for exactly this delivery id (constructor is
    // SendWebhookDeliveryJob(public int $deliveryId), confirmed with the delivery agent).
    Bus::assertDispatched(
        SendWebhookDeliveryJob::class,
        fn (SendWebhookDeliveryJob $job): bool => $job->deliveryId === $delivery->id,
    );
});

it('does not retry a delivery that belongs to another subscription', function () {
    Bus::fake();
    [$owner, $app] = S::ownedApp();
    $sub = S::subscription($app);
    $otherSub = S::subscription($app, ['name' => 'Other']);
    $delivery = S::delivery($app, $otherSub, WebhookDeliveryStatus::Failed);

    // Delivery id nested under the wrong subscription → not found (cross-resource guard).
    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/webhooks/{$sub->id}/deliveries/{$delivery->id}/retry")
        ->assertNotFound();
});
