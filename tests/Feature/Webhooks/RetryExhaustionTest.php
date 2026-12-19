<?php

/*
 * Phase 3 — delivery reliability. The persistent attempt limit must hold ACROSS worker crashes,
 * including the crash-before-result-recording path: a worker killed between the fenced claim (which
 * increments `attempts`) and the fenced result write leaves a Processing row that the reconciler
 * re-dispatches. Without a claim-time cap this re-dispatches without bound. The guard terminalizes
 * the row — under the claimer's own fence, never from the reconciler — once attempts exceed the
 * budget, recording the outcome as UNKNOWN (the abandoned attempt may already have sent the request)
 * rather than a confirmed failure. A fake in-memory transport is injected so NO real HTTP is sent.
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

beforeEach(function (): void {
    Illuminate\Support\Facades\Artisan::call('migrate', [
        '--path' => dirname(__DIR__, 3).'/database/migrations',
        '--realpath' => true,
    ]);
    config()->set('mozia.webhooks.available', true);
});

/** A WebhookTransport that counts sends and can simulate a worker dying mid-send by throwing. */
class CountingWebhookTransport implements WebhookTransport
{
    public int $calls = 0;

    public function __construct(private WebhookTransportResponse $response, private bool $throw = false) {}

    public function send(string $url, string $rawBody, array $headers, int $connectTimeout, int $timeout, int $maxResponseBytes): WebhookTransportResponse
    {
        $this->calls++;
        if ($this->throw) {
            throw new RuntimeException('simulated worker crash mid-send');
        }

        return $this->response;
    }

    public function exchange(string $url, string $rawBody, array $headers, int $connectTimeout, int $timeout, int $maxResponseBytes): WebhookTransportResponse
    {
        return $this->send($url, $rawBody, $headers, $connectTimeout, $timeout, $maxResponseBytes);
    }

    public function assertDestinationAllowed(string $url): void {}
}

function exhaustionDelivery(array $deliveryAttrs = [], ?App $app = null): WebhookDelivery
{
    $app ??= App::factory()->create();
    $subscription = WebhookSubscription::create([
        'app_id' => $app->id,
        'name' => 'test',
        'url' => 'https://receiver.example.com/hook',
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

function runWebhook(WebhookDelivery $delivery, CountingWebhookTransport $transport): WebhookDelivery
{
    (new SendWebhookDeliveryJob($delivery->id))->handle($transport, new WebhookSigner, new WebhookEventEnvelope);

    return $delivery->fresh();
}

it('terminalizes an over-budget claim WITHOUT sending, recording an unknown outcome', function (): void {
    config()->set('mozia.webhooks.max_attempts', 3);
    $delivery = exhaustionDelivery(['attempts' => 3]); // claim → 4 > 3 budget
    $transport = new CountingWebhookTransport(WebhookTransportResponse::http(200, 'ok'));

    $fresh = runWebhook($delivery, $transport);

    expect($transport->calls)->toBe(0) // never sent
        ->and($fresh->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($fresh->last_error_code)->toBe('retry_exhausted_outcome_unknown')
        ->and($fresh->attempts)->toBe(4)
        ->and($fresh->claimed_by)->toBeNull()
        ->and($fresh->next_attempt_at)->toBeNull();
});

it('still sends the final allowed attempt (attempts == max) and can deliver', function (): void {
    config()->set('mozia.webhooks.max_attempts', 3);
    $delivery = exhaustionDelivery(['attempts' => 2]); // claim → 3 == max: a legitimate final attempt
    $transport = new CountingWebhookTransport(WebhookTransportResponse::http(200, 'ok'));

    $fresh = runWebhook($delivery, $transport);

    expect($transport->calls)->toBe(1)
        ->and($fresh->status)->toBe(WebhookDeliveryStatus::Delivered)
        ->and($fresh->attempts)->toBe(3);
});

it('records a CONFIRMED failure (not unknown) when the final attempt gets a definite retryable response', function (): void {
    config()->set('mozia.webhooks.max_attempts', 3);
    $delivery = exhaustionDelivery(['attempts' => 2]); // claim → 3 == max, then 503 exhausts
    $transport = new CountingWebhookTransport(WebhookTransportResponse::http(503, ''));

    $fresh = runWebhook($delivery, $transport);

    expect($transport->calls)->toBe(1) // the final attempt WAS sent
        ->and($fresh->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($fresh->last_error_code)->toBe('http_503'); // confirmed outcome, distinct from unknown
});

it('bounds a crash-before-record loop to max executions, then self-heals to a terminal unknown', function (): void {
    config()->set('mozia.webhooks.max_attempts', 3);
    $delivery = exhaustionDelivery();
    $crashing = new CountingWebhookTransport(WebhookTransportResponse::http(200, 'ok'), throw: true);

    // Each cycle: the worker claims (attempts++), sends, then "crashes" (throws) before recording,
    // leaving a Processing row. The reconciler re-staling is simulated by ageing claimed_at.
    for ($i = 1; $i <= 3; $i++) {
        try {
            (new SendWebhookDeliveryJob($delivery->id))->handle($crashing, new WebhookSigner, new WebhookEventEnvelope);
        } catch (RuntimeException) {
            // worker died mid-send
        }
        $fresh = WebhookDelivery::query()->find($delivery->id);
        expect($fresh->status)->toBe(WebhookDeliveryStatus::Processing)
            ->and($fresh->attempts)->toBe($i);
        // The reconciler's stale window elapses (a dead worker's claim ages out). Age via the query
        // builder so no stale in-memory model attribute is written back.
        WebhookDelivery::query()->whereKey($delivery->id)->update(['claimed_at' => now()->subSeconds(1000)]);
    }

    // The next claim is over budget (3 → 4): the guard terminalizes WITHOUT a 4th send (no throw).
    (new SendWebhookDeliveryJob($delivery->id))->handle($crashing, new WebhookSigner, new WebhookEventEnvelope);

    $fresh = $delivery->fresh();
    expect($crashing->calls)->toBe(3) // only the three crashing attempts sent; the 4th was guarded
        ->and($fresh->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($fresh->last_error_code)->toBe('retry_exhausted_outcome_unknown')
        ->and($fresh->attempts)->toBe(4);
});

it('terminalizes only the targeted tenant row, leaving another app\'s delivery untouched', function (): void {
    config()->set('mozia.webhooks.max_attempts', 3);
    $appA = App::factory()->create();
    $appB = App::factory()->create();
    $over = exhaustionDelivery(['attempts' => 3], $appA);
    $other = exhaustionDelivery(['attempts' => 0], $appB);

    runWebhook($over, new CountingWebhookTransport(WebhookTransportResponse::http(200, 'ok')));

    expect($over->fresh()->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($other->fresh()->status)->toBe(WebhookDeliveryStatus::Queued) // untouched
        ->and($other->fresh()->attempts)->toBe(0);
});

it('does not run or terminalize a non-default higher budget prematurely', function (): void {
    config()->set('mozia.webhooks.max_attempts', 10); // non-default
    $delivery = exhaustionDelivery(['attempts' => 5]); // claim → 6, well under 10
    $transport = new CountingWebhookTransport(WebhookTransportResponse::http(200, 'ok'));

    $fresh = runWebhook($delivery, $transport);

    expect($transport->calls)->toBe(1) // proceeds normally
        ->and($fresh->status)->toBe(WebhookDeliveryStatus::Delivered)
        ->and($fresh->attempts)->toBe(6);
});
