<?php

/*
 * §20 — Controlled local end-to-end delivery against a REAL loopback HTTP receiver, using the REAL
 * SafeCurlWebhookTransport (no fake). Gated behind MOZIA_E2E=true so it never runs in the normal
 * suite (which has no receiver process). The receiver binds 127.0.0.1 only and is started/stopped
 * here; a test-scoped config permits the loopback destination WITHOUT touching the default
 * public-HTTPS policy (the defaults are restored after each test by the fresh config each run).
 *
 * Proven live: a correctly-signed request is received and independently verified over the raw body;
 * a 302 is NOT followed; a transient 500 retries then succeeds with a STABLE event id (receiver
 * dedup basis); an oversized response body is bounded; a disabled subscription is never delivered.
 */

use App\Jobs\SendWebhookDeliveryJob;
use App\Models\WebhookDelivery;
use App\Models\WebhookEvent;
use App\Models\WebhookSubscription;
use App\Services\Webhooks\Dispatch\WebhookFanoutService;
use App\Services\Webhooks\Signing\WebhookSigner;
use App\Services\Webhooks\Transport\IpAddressPolicy;
use App\Services\Webhooks\Transport\SafeCurlWebhookTransport;
use App\Services\Webhooks\Transport\SystemDnsResolver;
use App\Services\Webhooks\Transport\WebhookTransport;
use App\Services\Webhooks\WebhookDeliveryStatus;
use App\Services\Webhooks\WebhookEventEnvelope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\Apps\app\Models\App;

uses(RefreshDatabase::class);

const E2E_PORT = 58080;
const E2E_SECRET = 'a1b2c3d4e5f60718293a4b5c6d7e8f90112233445566778899aabbccddeeff00';

/** Skip the whole file unless explicitly enabled. */
beforeEach(function () {
    if (getenv('MOZIA_E2E') !== 'true') {
        $this->markTestSkipped('E2E receiver test: set MOZIA_E2E=true to run.');
    }

    $this->e2eLog = sys_get_temp_dir().'/mozia-e2e-'.getmypid().'.jsonl';
    @unlink($this->e2eLog);
    @unlink($this->e2eLog.'.flaky');

    $receiver = __DIR__.'/Support/receiver.php';
    $docroot = __DIR__.'/Support';
    // Route every request to receiver.php regardless of path.
    $env = ['E2E_LOG' => $this->e2eLog, 'E2E_SECRET' => E2E_SECRET, 'E2E_FLAKY_SUCCEED_ON' => '2', 'E2E_SLOW_SECONDS' => '20'];
    $cmd = ['php', '-S', '127.0.0.1:'.E2E_PORT, '-t', $docroot, $receiver];
    $this->e2eProc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_merge(getenv() ?: [], $env));
    $this->e2ePipes = $pipes;

    // Wait for the listener.
    $up = false;
    for ($i = 0; $i < 100; $i++) {
        $c = @fsockopen('127.0.0.1', E2E_PORT, $e, $s, 0.1);
        if ($c) {
            fclose($c);
            $up = true;
            break;
        }
        usleep(50_000);
    }
    expect($up)->toBeTrue('receiver did not start');

    // Test-scoped destination policy: permit the loopback receiver only. Defaults are NOT persisted.
    config()->set('mozia.webhooks.allow_private', true);
    config()->set('mozia.webhooks.allowed_schemes', ['http', 'https']);
    config()->set('mozia.webhooks.allowed_ports', [E2E_PORT, 443]);
    $this->app->instance(WebhookTransport::class, SafeCurlWebhookTransport::fromConfig(new SystemDnsResolver, IpAddressPolicy::fromConfig()));
});

afterEach(function () {
    if (isset($this->e2eProc) && is_resource($this->e2eProc)) {
        proc_terminate($this->e2eProc);
        foreach (($this->e2ePipes ?? []) as $p) {
            if (is_resource($p)) {
                @fclose($p);
            }
        }
        proc_close($this->e2eProc);
    }
    @unlink($this->e2eLog ?? '');
    @unlink(($this->e2eLog ?? '').'.flaky');
});

/** Read the receiver's recorded requests. */
function receiverLog(string $file): array
{
    if (! is_file($file)) {
        return [];
    }

    return array_values(array_filter(array_map(
        fn ($l) => json_decode($l, true),
        file($file, FILE_IGNORE_NEW_LINES)
    )));
}

function e2eUrl(string $path): string
{
    return 'http://127.0.0.1:'.E2E_PORT.$path;
}

function makeSubscriptionAndEvent(string $path, array $subOverrides = []): array
{
    $app = App::factory()->create();
    $subscription = WebhookSubscription::create(array_merge([
        'app_id' => $app->id,
        'name' => 'e2e',
        'url' => e2eUrl($path),
        'events' => ['record.created'],
        'collection_id' => null,
        'enabled' => true,
        'signing_secret' => ['secret' => E2E_SECRET],
        'secret_version' => 1,
    ], $subOverrides));

    $event = WebhookEvent::create([
        'event_id' => (string) Str::ulid(),
        'app_id' => $app->id,
        'type' => 'record.created',
        'schema_version' => 1,
        'resource_type' => 'record',
        'resource_id' => '42',
        'collection_id' => null,
        'occurred_at' => now(),
        'payload' => [],
        'dispatched_at' => now(),
    ]);

    return [$app, $subscription, $event];
}

function runRealWorker(int $deliveryId): WebhookDelivery
{
    (new SendWebhookDeliveryJob($deliveryId))->handle(
        app(WebhookTransport::class),
        new WebhookSigner,
        new WebhookEventEnvelope,
    );

    return WebhookDelivery::findOrFail($deliveryId);
}

it('delivers a correctly-signed request that an independent verifier accepts', function () {
    [, , $event] = makeSubscriptionAndEvent('/ok');
    $ids = app(WebhookFanoutService::class)->fanOut($event);
    $delivery = runRealWorker($ids[0]);

    expect($delivery->status)->toBe(WebhookDeliveryStatus::Delivered)
        ->and($delivery->last_status_code)->toBe(200);

    $log = receiverLog($this->e2eLog);
    expect($log)->toHaveCount(1);
    $req = $log[0];
    expect($req['path'])->toBe('/ok')
        ->and($req['sig_present'])->toBeTrue()
        ->and($req['sig_ok'])->toBeTrue()          // signature verified over the RAW body
        ->and($req['fresh_ok'])->toBeTrue()        // timestamp within the replay window
        ->and($req['content_type'])->toBe('application/json')
        ->and($req['user_agent'])->toBe('Mozia-Webhooks/1.0')
        ->and($req['event_id'])->toBe($event->event_id);
});

it('does not follow a 302 redirect', function () {
    [, , $event] = makeSubscriptionAndEvent('/redirect');
    $ids = app(WebhookFanoutService::class)->fanOut($event);
    $delivery = runRealWorker($ids[0]);

    // A 3xx is classified Permanent (not followed, not retried).
    expect($delivery->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($delivery->last_status_code)->toBe(302);

    $log = receiverLog($this->e2eLog);
    // Exactly one request, at /redirect; the transport never hit the /ok redirect target.
    expect($log)->toHaveCount(1)
        ->and($log[0]['path'])->toBe('/redirect');
    expect(array_filter($log, fn ($r) => $r['path'] === '/ok'))->toBeEmpty();
});

it('retries a transient 500 then succeeds, keeping the same event id (receiver dedup basis)', function () {
    [, , $event] = makeSubscriptionAndEvent('/flaky');
    $ids = app(WebhookFanoutService::class)->fanOut($event);
    $deliveryId = $ids[0];

    $first = runRealWorker($deliveryId);
    expect($first->status)->toBe(WebhookDeliveryStatus::RetryPending)
        ->and($first->last_status_code)->toBe(500);

    // The reconciler re-dispatches once due; simulate that by clearing the backoff and re-running.
    WebhookDelivery::whereKey($deliveryId)->update(['next_attempt_at' => now()->subMinute()]);
    $second = runRealWorker($deliveryId);
    expect($second->status)->toBe(WebhookDeliveryStatus::Delivered)
        ->and($second->last_status_code)->toBe(200);

    $log = receiverLog($this->e2eLog);
    expect($log)->toHaveCount(2);
    // Both attempts carried the SAME event id (stable identity a receiver dedupes on)...
    expect($log[0]['event_id'])->toBe($event->event_id)
        ->and($log[1]['event_id'])->toBe($event->event_id);
    // ...and the SAME body (identical signed envelope).
    expect($log[0]['body_sha'])->toBe($log[1]['body_sha']);
    // ...but a distinct per-attempt delivery id header.
    expect($log[0]['delivery_id'])->not->toBe($log[1]['delivery_id']);
});

it('bounds an oversized response body', function () {
    [, , $event] = makeSubscriptionAndEvent('/big');
    $ids = app(WebhookFanoutService::class)->fanOut($event);
    $delivery = runRealWorker($ids[0]);

    expect($delivery->status)->toBe(WebhookDeliveryStatus::Delivered)
        ->and($delivery->last_status_code)->toBe(200)
        // response_summary is bounded well under the 64KB the receiver returned.
        ->and(strlen((string) $delivery->response_summary))->toBeLessThanOrEqual((int) config('mozia.webhooks.max_response_bytes', 2048));
});

it('never delivers to a disabled subscription', function () {
    [, $subscription, $event] = makeSubscriptionAndEvent('/ok');
    $ids = app(WebhookFanoutService::class)->fanOut($event);
    $subscription->update(['enabled' => false]);

    $delivery = runRealWorker($ids[0]);

    expect($delivery->status)->toBe(WebhookDeliveryStatus::Cancelled);
    expect(receiverLog($this->e2eLog))->toBeEmpty(); // no HTTP request was ever made
});
