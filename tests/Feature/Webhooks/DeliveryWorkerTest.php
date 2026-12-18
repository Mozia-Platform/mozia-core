<?php

/*
 * Delivery worker end-state + claim-fencing tests. A fake in-memory WebhookTransport is injected so
 * NO real HTTP is ever sent. Exercises the atomic fenced claim (stale worker dropped once a newer
 * token owns the row), re-validation (disabled/soft-deleted → Cancelled), and the 2xx/5xx/4xx
 * end states with retry bounds. WRITTEN, NOT EXECUTED in this static-checks-only phase.
 */

use App\Jobs\SendWebhookDeliveryJob;
use App\Models\WebhookDelivery;
use App\Models\WebhookEvent;
use App\Models\WebhookSubscription;
use App\Services\Webhooks\Signing\WebhookSigner;
use App\Services\Webhooks\Transport\WebhookTransport;
use App\Services\Webhooks\Transport\WebhookTransportResponse;
use App\Services\Webhooks\WebhookDeliveryStatus;
use App\Services\Webhooks\WebhookEventEnvelope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\Apps\app\Models\App;

uses(RefreshDatabase::class);

/** A WebhookTransport that records the call and returns a scripted response — never touches network. */
function fakeTransport(WebhookTransportResponse $response, ?array &$captured = null): WebhookTransport
{
    return new class($response, $captured) implements WebhookTransport
    {
        public function __construct(private WebhookTransportResponse $response, private ?array &$captured) {}

        public function send(string $url, string $rawBody, array $headers, int $connectTimeout, int $timeout, int $maxResponseBytes): WebhookTransportResponse
        {
            $this->captured = compact('url', 'rawBody', 'headers');

            return $this->response;
        }

        public function exchange(string $url, string $rawBody, array $headers, int $connectTimeout, int $timeout, int $maxResponseBytes): WebhookTransportResponse
        {
            return $this->send($url, $rawBody, $headers, $connectTimeout, $timeout, $maxResponseBytes);
        }

        public function assertDestinationAllowed(string $url): void {}
    };
}

function makeDelivery(array $subAttrs = [], array $deliveryAttrs = []): WebhookDelivery
{
    $app = App::factory()->create();

    $subscription = WebhookSubscription::create(array_merge([
        'app_id' => $app->id,
        'name' => 'test',
        'url' => 'https://receiver.example.com/hook',
        'events' => ['record.created'],
        'collection_id' => null,
        'enabled' => true,
        'signing_secret' => ['secret' => str_repeat('ab', 32)], // EncryptedPluginConfig stores an array
        'secret_version' => 1,
    ], $subAttrs));

    $event = WebhookEvent::create([
        'event_id' => (string) Str::ulid(),
        'app_id' => $app->id,
        'type' => 'record.created',
        'schema_version' => 1,
        'resource_type' => 'record',
        'resource_id' => '3',
        'collection_id' => null,
        'occurred_at' => now(),
        'payload' => [],
    ]);

    return WebhookDelivery::create(array_merge([
        'webhook_event_id' => $event->id,
        'subscription_id' => $subscription->id,
        'app_id' => $app->id,
        'event_id' => $event->event_id,
        'status' => WebhookDeliveryStatus::Queued->value,
        'attempts' => 0,
    ], $deliveryAttrs));
}

function runJob(WebhookDelivery $delivery, WebhookTransportResponse $response): WebhookDelivery
{
    (new SendWebhookDeliveryJob($delivery->id))->handle(
        fakeTransport($response),
        new WebhookSigner,
        new WebhookEventEnvelope,
    );

    return $delivery->fresh();
}

it('marks a 2xx response as Delivered and records the status code', function () {
    $delivery = makeDelivery();

    $fresh = runJob($delivery, WebhookTransportResponse::http(200, 'ok'));

    expect($fresh->status)->toBe(WebhookDeliveryStatus::Delivered)
        ->and($fresh->last_status_code)->toBe(200)
        ->and($fresh->delivered_at)->not->toBeNull()
        ->and($fresh->attempts)->toBe(1)
        ->and($fresh->claimed_by)->toBeNull();
});

it('schedules a retry on 500 with a future next_attempt_at', function () {
    config()->set('mozia.webhooks.max_attempts', 8);
    $delivery = makeDelivery();

    $fresh = runJob($delivery, WebhookTransportResponse::http(500, 'err'));

    expect($fresh->status)->toBe(WebhookDeliveryStatus::RetryPending)
        ->and($fresh->last_status_code)->toBe(500)
        ->and($fresh->next_attempt_at)->not->toBeNull()
        ->and($fresh->claimed_by)->toBeNull();
});

it('honours a capped Retry-After on 429', function () {
    config()->set('mozia.webhooks.max_retry_after', 100);
    $delivery = makeDelivery();

    $fresh = runJob($delivery, WebhookTransportResponse::http(429, '', 99999));

    expect($fresh->status)->toBe(WebhookDeliveryStatus::RetryPending)
        ->and($fresh->next_attempt_at->getTimestamp())->toBeLessThanOrEqual(now()->addSeconds(101)->getTimestamp());
});

it('fails permanently on 404', function () {
    $delivery = makeDelivery();

    $fresh = runJob($delivery, WebhookTransportResponse::http(404, 'not found'));

    expect($fresh->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($fresh->last_status_code)->toBe(404);
});

it('fails after attempts reach the max on a retryable response', function () {
    config()->set('mozia.webhooks.max_attempts', 3);
    $delivery = makeDelivery([], ['attempts' => 3]); // post-claim becomes 4 > max → exhausted

    $fresh = runJob($delivery, WebhookTransportResponse::http(503, ''));

    expect($fresh->status)->toBe(WebhookDeliveryStatus::Failed);
});

it('cancels a delivery whose subscription was disabled after queueing', function () {
    $delivery = makeDelivery(['enabled' => false]);

    $fresh = runJob($delivery, WebhookTransportResponse::http(200, 'ok'));

    expect($fresh->status)->toBe(WebhookDeliveryStatus::Cancelled)
        ->and($fresh->last_error_code)->toBe('subscription_inactive');
});

it('cancels a delivery whose subscription was soft-deleted', function () {
    $delivery = makeDelivery();
    $delivery->subscription->delete();

    $fresh = runJob($delivery, WebhookTransportResponse::http(200, 'ok'));

    expect($fresh->status)->toBe(WebhookDeliveryStatus::Cancelled);
});

it('is a no-op on a terminal row (idempotent re-run guard)', function () {
    $delivery = makeDelivery([], ['status' => WebhookDeliveryStatus::Delivered->value, 'attempts' => 1]);

    $fresh = runJob($delivery, WebhookTransportResponse::http(500, 'should be ignored'));

    expect($fresh->status)->toBe(WebhookDeliveryStatus::Delivered)
        ->and($fresh->attempts)->toBe(1); // claim never incremented it
});

it('drops a stale/superseded worker: a row freshly owned by a newer token is left untouched', function () {
    // Simulate a newer attempt that already claimed the row moments ago.
    $delivery = makeDelivery([], [
        'status' => WebhookDeliveryStatus::Processing->value,
        'attempts' => 1,
        'claimed_at' => now(),
        'claimed_by' => 'worker:other:999:'.Str::uuid(),
    ]);

    // This (duplicate) run cannot claim the fresh Processing row → it must change nothing.
    $fresh = runJob($delivery, WebhookTransportResponse::http(200, 'ok'));

    expect($fresh->status)->toBe(WebhookDeliveryStatus::Processing)
        ->and($fresh->attempts)->toBe(1)
        ->and($fresh->delivered_at)->toBeNull();
});

it('can claim a row whose Processing claim has gone stale', function () {
    config()->set('mozia.webhooks.max_attempts', 8);
    $delivery = makeDelivery([], [
        'status' => WebhookDeliveryStatus::Processing->value,
        'attempts' => 1,
        'claimed_at' => now()->subSeconds(1000), // stale
        'claimed_by' => 'worker:dead:1:'.Str::uuid(),
    ]);

    $fresh = runJob($delivery, WebhookTransportResponse::http(200, 'ok'));

    expect($fresh->status)->toBe(WebhookDeliveryStatus::Delivered)
        ->and($fresh->attempts)->toBe(2); // the stale claim was taken over and re-incremented
});

it('signs the request and sets the documented headers without leaking the secret', function () {
    $captured = null;
    $delivery = makeDelivery();

    (new SendWebhookDeliveryJob($delivery->id))->handle(
        fakeTransport(WebhookTransportResponse::http(200, 'ok'), $captured),
        new WebhookSigner,
        new WebhookEventEnvelope,
    );

    expect($captured['headers'])->toHaveKeys([
        'Content-Type', 'User-Agent',
        WebhookSigner::HEADER_ID, WebhookSigner::HEADER_EVENT_ID,
        WebhookSigner::HEADER_TIMESTAMP, WebhookSigner::HEADER_SIGNATURE,
    ])
        ->and($captured['headers'][WebhookSigner::HEADER_SIGNATURE])->toStartWith('v1=')
        ->and($captured['headers']['User-Agent'])->toBe('Mozia-Webhooks/1.0')
        // the raw secret must never appear in the serialized body or any header value.
        ->and($captured['rawBody'])->not->toContain(str_repeat('ab', 32))
        ->and(implode(' ', $captured['headers']))->not->toContain(str_repeat('ab', 32));
});
