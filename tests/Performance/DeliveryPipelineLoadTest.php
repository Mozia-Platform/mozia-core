<?php

/*
 * Phase 4 (Operational Readiness) — bounded LOCAL load + soak micro-benchmark for the webhook
 * delivery pipeline: the fenced claim -> send -> record cycle (the same path the 1.6.2 retry
 * guard protects), driven through the REAL SendWebhookDeliveryJob against a REAL Postgres.
 *
 * SCOPE / HONESTY: this is a LOCAL MICRO-BENCHMARK, not a production-capacity claim. A no-network
 * counting transport stands in for the external endpoint, so the measured number is the cost of
 * the DB claim + PHP dispatch + record write on THIS host — deliberately excluding network/provider
 * latency and real worker/queue-driver overhead. It answers "does the pipeline sustain bounded
 * throughput and recover from an interrupted worker under load", not "how many req/s in production".
 *
 * OPT-IN: skipped in the normal suite (so `pest`, CI and the default preflight never run it). Set
 * MOZIA_PERF=1 to run; MOZIA_PERF_N (default 200) and MOZIA_PERF_SOAK_SECONDS (default 15) bound it.
 */

use App\Jobs\SendWebhookDeliveryJob;
use App\Models\WebhookDelivery;
use App\Models\WebhookEvent;
use App\Models\WebhookSubscription;
use App\Services\Webhooks\Transport\WebhookTransport;
use App\Services\Webhooks\Transport\WebhookTransportResponse;
use App\Services\Webhooks\WebhookDeliveryStatus;
use App\Support\LoadTesting\RealtimeLoadTestStats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Modules\Apps\app\Models\App;

// tests/Performance is outside the Feature/Unit suites, so bind the app-bootstrapping base
// TestCase explicitly (Pest only auto-binds it under Feature).
uses(Tests\TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    Artisan::call('migrate', [
        '--path' => dirname(__DIR__, 2).'/database/migrations',
        '--realpath' => true,
    ]);
    config()->set('mozia.webhooks.available', true);
    $this->app[Illuminate\Contracts\Console\Kernel::class]
        ->registerCommand(app(\App\Console\Commands\WebhookDispatchDueCommand::class));
});

/** No-network transport that COUNTS sends and always 200s, so timing is pure pipeline cost. */
class PerfCountingTransport implements WebhookTransport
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

function perfSubscription(): WebhookSubscription
{
    $app = App::factory()->create();

    return WebhookSubscription::create([
        'app_id' => $app->id,
        'name' => 'perf',
        'url' => 'https://receiver.example.com/hook',
        'events' => ['record.created'],
        'collection_id' => null,
        'enabled' => true,
        'signing_secret' => ['secret' => str_repeat('ab', 32)],
        'secret_version' => 1,
    ]);
}

/** A fresh event + a Queued, immediately-deliverable delivery for the given subscription. */
function perfQueuedDelivery(WebhookSubscription $subscription): WebhookDelivery
{
    $event = WebhookEvent::create([
        'event_id' => (string) Str::ulid(),
        'app_id' => $subscription->app_id,
        'type' => 'record.created',
        'schema_version' => 1,
        'resource_type' => 'record',
        'resource_id' => (string) random_int(1, 1_000_000),
        'collection_id' => null,
        'occurred_at' => now(),
        'dispatched_at' => now(),
        'payload' => [],
    ]);

    return WebhookDelivery::create([
        'webhook_event_id' => $event->id,
        'subscription_id' => $subscription->id,
        'app_id' => $subscription->app_id,
        'event_id' => $event->event_id,
        'status' => WebhookDeliveryStatus::Queued->value,
        'attempts' => 0,
    ]);
}

it('measures delivery-pipeline throughput + latency (bounded local micro-benchmark)', function (): void {
    $n = max(1, (int) (getenv('MOZIA_PERF_N') ?: 200));

    $transport = new PerfCountingTransport;
    $this->app->instance(WebhookTransport::class, $transport);

    $subscription = perfSubscription();

    // Pre-create the queued deliveries OUTSIDE the timed window (setup cost excluded).
    $ids = [];
    for ($i = 0; $i < $n; $i++) {
        $ids[] = perfQueuedDelivery($subscription)->id;
    }

    // Warm the path (opcache / PG connection / query plan) with 3 un-measured dispatches.
    foreach (array_slice($ids, 0, min(3, $n)) as $warmId) {
        SendWebhookDeliveryJob::dispatchSync($warmId);
    }
    $measuredIds = array_slice($ids, min(3, $n));

    $latencies = [];
    $startAll = hrtime(true);
    foreach ($measuredIds as $id) {
        $t0 = hrtime(true);
        SendWebhookDeliveryJob::dispatchSync($id);
        $latencies[] = (hrtime(true) - $t0) / 1e6; // milliseconds
    }
    $totalSeconds = (hrtime(true) - $startAll) / 1e9;

    $measured = count($measuredIds);
    $delivered = WebhookDelivery::query()
        ->whereIn('id', $ids)
        ->where('status', WebhookDeliveryStatus::Delivered->value)
        ->count();
    $throughput = $measured / max($totalSeconds, 1e-9);
    $peakMb = memory_get_peak_usage(true) / (1024 * 1024);

    fwrite(STDERR, sprintf(
        "\n[PERF] delivery-pipeline: n=%d delivered=%d sends=%d window=%.3fs throughput=%.1f ops/s | "
        ."lat_ms avg=%.3f p50=%.3f p95=%.3f p99=%.3f max=%.3f | peak_mem=%.1fMB\n",
        $n, $delivered, $transport->calls, $totalSeconds, $throughput,
        RealtimeLoadTestStats::average($latencies),
        RealtimeLoadTestStats::percentile($latencies, 50),
        RealtimeLoadTestStats::percentile($latencies, 95),
        RealtimeLoadTestStats::percentile($latencies, 99),
        RealtimeLoadTestStats::percentile($latencies, 100),
        $peakMb,
    ));

    // In this run every queued delivery resolved to Delivered with one send each (duplicate-free
    // observation under the test — NOT an exactly-once guarantee; semantics are bounded at-least-once).
    expect($delivered)->toBe($n)
        ->and($transport->calls)->toBe($n)
        ->and($throughput)->toBeGreaterThan(0.0);
})->skip(getenv('MOZIA_PERF') !== '1', 'opt-in load benchmark: run with MOZIA_PERF=1');

it('sustains a bounded soak and recovers from worker interruption without unbounded re-dispatch', function (): void {
    config()->set('mozia.webhooks.max_attempts', 3);
    $seconds = max(1.0, (float) (getenv('MOZIA_PERF_SOAK_SECONDS') ?: 15));

    $transport = new PerfCountingTransport;
    $this->app->instance(WebhookTransport::class, $transport);

    $subscription = perfSubscription();

    $processed = 0;
    $recoveries = 0;
    $deadline = microtime(true) + $seconds;

    while (microtime(true) < $deadline) {
        // Steady-state: a normal delivery flows through the pipeline.
        SendWebhookDeliveryJob::dispatchSync(perfQueuedDelivery($subscription)->id);
        $processed++;

        // Periodically inject a CRASHED-worker artifact: a stale, over-budget Processing row (a dead
        // worker's leftover). The REAL reconciler re-dispatches it; the 1.6.2 claim-time guard must
        // terminalize it UNDER its fence — bounded — instead of sending again or looping forever.
        if ($processed % 25 === 0) {
            $stale = perfQueuedDelivery($subscription);
            $stale->update([
                'status' => WebhookDeliveryStatus::Processing->value,
                'attempts' => 3, // at budget; the re-claim increments to 4 (> 3) and must be guarded
                'claimed_at' => now()->subSeconds(1000),
                'claimed_by' => 'dead-worker',
            ]);
            $sendsBefore = $transport->calls;

            Artisan::call('mozia:webhook-dispatch', ['--stale' => 300]);

            $fresh = $stale->fresh();
            expect($fresh->status)->toBe(WebhookDeliveryStatus::Failed)          // terminalized
                ->and($fresh->last_error_code)->toBe('retry_exhausted_outcome_unknown') // UNKNOWN, not confirmed
                ->and($fresh->attempts)->toBe(4)                                 // one re-claim, then stopped
                ->and($transport->calls)->toBe($sendsBefore);                    // guard fired: NO extra send
            $recoveries++;
        }
    }

    $peakMb = memory_get_peak_usage(true) / (1024 * 1024);
    $throughput = $processed / $seconds;

    fwrite(STDERR, sprintf(
        "\n[PERF] soak: duration=%.1fs processed=%d throughput=%.1f ops/s recoveries=%d peak_mem=%.1fMB\n",
        $seconds, $processed, $throughput, $recoveries, $peakMb,
    ));

    expect($processed)->toBeGreaterThan(0)
        ->and($recoveries)->toBeGreaterThan(0);
})->skip(getenv('MOZIA_PERF') !== '1', 'opt-in soak benchmark: run with MOZIA_PERF=1');
