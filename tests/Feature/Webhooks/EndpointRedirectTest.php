<?php

/*
 * Security acceptance §18.12 — an endpoint (url) change after a delivery has been queued must NOT
 * redirect that already-queued delivery to the new destination. The destination is snapshotted on
 * the delivery row at fan-out (target_url), under the subscription config trusted at that moment,
 * and the worker delivers to the snapshot — never re-reading the live subscription url. The SSRF
 * transport still re-validates the snapshot at connect time.
 */

use App\Jobs\SendWebhookDeliveryJob;
use App\Models\WebhookEvent;
use App\Models\WebhookSubscription;
use App\Services\Webhooks\Dispatch\WebhookFanoutService;
use App\Services\Webhooks\Signing\WebhookSigner;
use App\Services\Webhooks\Transport\WebhookTransport;
use App\Services\Webhooks\Transport\WebhookTransportResponse;
use App\Services\Webhooks\WebhookDeliveryStatus;
use App\Services\Webhooks\WebhookEventEnvelope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\Apps\app\Models\App;

uses(RefreshDatabase::class);

/** A transport that records the url it was asked to deliver to and returns 200. */
function capturingTransport(?string &$seenUrl): WebhookTransport
{
    return new class($seenUrl) implements WebhookTransport
    {
        public function __construct(private ?string &$seenUrl) {}

        public function send(string $url, string $rawBody, array $headers, int $connectTimeout, int $timeout, int $maxResponseBytes): WebhookTransportResponse
        {
            $this->seenUrl = $url;

            return WebhookTransportResponse::http(200, 'ok');
        }

        public function exchange(string $url, string $rawBody, array $headers, int $connectTimeout, int $timeout, int $maxResponseBytes): WebhookTransportResponse
        {
            return $this->send($url, $rawBody, $headers, $connectTimeout, $timeout, $maxResponseBytes);
        }

        public function assertDestinationAllowed(string $url): void {}
    };
}

function queueOneDelivery(string $url): array
{
    $app = App::factory()->create();
    $subscription = WebhookSubscription::create([
        'app_id' => $app->id,
        'name' => 'hook',
        'url' => $url,
        'events' => ['record.created'],
        'collection_id' => null,
        'enabled' => true,
        'signing_secret' => ['secret' => str_repeat('ab', 32)],
        'secret_version' => 1,
    ]);

    $event = WebhookEvent::create([
        'event_id' => (string) Str::ulid(),
        'app_id' => $app->id,
        'type' => 'record.created',
        'schema_version' => 1,
        'resource_type' => 'record',
        'resource_id' => '1',
        'collection_id' => null,
        'occurred_at' => now(),
        'payload' => [],
        'dispatched_at' => now(),
    ]);

    $ids = app(WebhookFanoutService::class)->fanOut($event);

    return [$subscription, $event, \App\Models\WebhookDelivery::query()->findOrFail($ids[0])];
}

it('snapshots the destination url on the delivery at fan-out', function () {
    [, , $delivery] = queueOneDelivery('https://original.example.com/hook');

    expect($delivery->target_url)->toBe('https://original.example.com/hook');
});

it('does not redirect an already-queued delivery when the subscription url is later changed', function () {
    [$subscription, , $delivery] = queueOneDelivery('https://original.example.com/hook');

    // Operator (or a compromised/mistaken edit) repoints the subscription AFTER the delivery queued.
    $subscription->update(['url' => 'https://elsewhere.example.com/hook']);

    $seenUrl = null;
    (new SendWebhookDeliveryJob($delivery->id))->handle(
        capturingTransport($seenUrl),
        new WebhookSigner,
        new WebhookEventEnvelope,
    );

    // The worker delivered to the ORIGINAL snapshotted destination, not the changed one.
    expect($seenUrl)->toBe('https://original.example.com/hook')
        ->and($seenUrl)->not->toBe('https://elsewhere.example.com/hook');

    expect($delivery->fresh()->status)->toBe(WebhookDeliveryStatus::Delivered);
});

it('falls back to the live subscription url for a legacy delivery with no snapshot', function () {
    [$subscription, $event, $delivery] = queueOneDelivery('https://original.example.com/hook');

    // Simulate a pre-upgrade row written before target_url existed.
    $delivery->forceFill(['target_url' => null])->save();
    $subscription->update(['url' => 'https://current.example.com/hook']);

    $seenUrl = null;
    (new SendWebhookDeliveryJob($delivery->id))->handle(
        capturingTransport($seenUrl),
        new WebhookSigner,
        new WebhookEventEnvelope,
    );

    expect($seenUrl)->toBe('https://current.example.com/hook');
});
