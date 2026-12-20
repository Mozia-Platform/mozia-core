<?php

/*
 * Phase 3 — delivery reliability (reconciler ↔ guard, end-to-end).
 *
 * Two existing suites prove the two halves of the fix in isolation:
 *   - DispatchClaimTest drives the REAL reconciler command but under Bus::fake, so the job never runs
 *     (it asserts a re-dispatch was *enqueued* for a stale-claimed Processing row).
 *   - RetryExhaustionTest drives the job directly, ageing claimed_at by hand to simulate the stale
 *     window, and proves the claim-time guard terminalizes an over-budget claim.
 *
 * This closes the gap BETWEEN them — the actual defect loop — with no simulated transport crash and no
 * hand-written job invocation: the genuinely stale, over-budget Processing row is picked up by the REAL
 * `mozia:webhook-dispatch` reconciler, the job ACTUALLY RUNS (sync queue), its own atomic claim
 * increments attempts past the budget, and the guard terminalizes the row under its own fence. A second
 * reconciler pass then leaves the terminal row untouched — the re-dispatch is bounded, not unbounded.
 *
 * A non-throwing counting transport is bound into the container so the sync-dispatched job resolves it;
 * `calls === 0` proves the guard fires on the claim path BEFORE any send would have gone out.
 */

use App\Jobs\SendWebhookDeliveryJob;
use App\Models\WebhookDelivery;
use App\Models\WebhookEvent;
use App\Models\WebhookSubscription;
use App\Services\Webhooks\Transport\WebhookTransport;
use App\Services\Webhooks\Transport\WebhookTransportResponse;
use App\Services\Webhooks\WebhookDeliveryStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Modules\Apps\app\Models\App;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Illuminate\Support\Facades\Artisan::call('migrate', [
        '--path' => dirname(__DIR__, 3).'/database/migrations',
        '--realpath' => true,
    ]);
    config()->set('mozia.webhooks.available', true);
    // The reconciler command is resolved by name; register it explicitly (mirrors DispatchClaimTest).
    $this->app[Illuminate\Contracts\Console\Kernel::class]
        ->registerCommand(app(\App\Console\Commands\WebhookDispatchDueCommand::class));
});

/** A no-network transport that COUNTS sends, so a guarded (never-sent) delivery asserts calls === 0. */
class ReconcilerCountingTransport implements WebhookTransport
{
    public int $calls = 0;

    public function send(string $url, string $rawBody, array $headers, int $connectTimeout, int $timeout, int $maxResponseBytes): WebhookTransportResponse
    {
        $this->calls++;

        return WebhookTransportResponse::http(200, 'ok');
    }

    public function exchange(string $url, string $rawBody, array $headers, int $connectTimeout, int $timeout, int $maxResponseBytes): WebhookTransportResponse
    {
        return $this->send($url, $rawBody, $headers, $connectTimeout, $timeout, $maxResponseBytes);
    }

    public function assertDestinationAllowed(string $url): void {}
}

/** A fully-valid, currently-deliverable webhook delivery (absent the guard it WOULD send). */
function reconcilerExhaustionDelivery(array $deliveryAttrs): WebhookDelivery
{
    $app = App::factory()->create();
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
        'dispatched_at' => now(),
        'payload' => [],
    ]);

    return WebhookDelivery::create(array_merge([
        'webhook_event_id' => $event->id,
        'subscription_id' => $subscription->id,
        'app_id' => $app->id,
        'event_id' => $event->event_id,
    ], $deliveryAttrs));
}

it('bounds the real reconciler + job loop: a stale over-budget Processing row is terminalized by the guard, not re-dispatched forever', function (): void {
    config()->set('mozia.webhooks.max_attempts', 3);

    $transport = new ReconcilerCountingTransport;
    $this->app->instance(WebhookTransport::class, $transport);

    // A dead worker's leftover: Processing, claim gone stale (aged well past the 300s window), attempts
    // already AT the budget (3) — so the next claim increments to 4 (> 3) and must be guarded away.
    $delivery = reconcilerExhaustionDelivery([
        'status' => WebhookDeliveryStatus::Processing->value,
        'attempts' => 3,
        'claimed_at' => now()->subSeconds(1000),
        'claimed_by' => 'dead-worker',
    ]);

    // The REAL reconciler re-dispatches the stale row; the sync queue runs the job inline.
    Artisan::call('mozia:webhook-dispatch', ['--stale' => 300]);

    $fresh = $delivery->fresh();
    expect($transport->calls)->toBe(0) // guard fired on the claim path, before any send
        ->and($fresh->status)->toBe(WebhookDeliveryStatus::Failed) // terminal
        ->and($fresh->last_error_code)->toBe('retry_exhausted_outcome_unknown') // UNKNOWN, not confirmed
        ->and($fresh->attempts)->toBe(4) // the re-claim incremented once, then stopped
        ->and($fresh->claimed_by)->toBeNull(); // fence released on terminalization

    // Bounded: a second reconciler pass must not resurrect or re-send the now-terminal row.
    Artisan::call('mozia:webhook-dispatch', ['--stale' => 300]);

    $again = $delivery->fresh();
    expect($transport->calls)->toBe(0)
        ->and($again->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($again->attempts)->toBe(4); // no further claim/increment
})->skip(! class_exists(SendWebhookDeliveryJob::class), 'requires SendWebhookDeliveryJob');
