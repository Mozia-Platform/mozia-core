<?php

/*
 * §6 — LIVE timeout & response-limit enforcement against a controlled HTTPS receiver, driving the
 * REAL SafeCurlWebhookTransport. Gated behind MOZIA_TLS_E2E=true. Elapsed times are recorded and
 * asserted against the configured bounds (not mocked).
 *
 * Proven LIVE:
 *  - overall request timeout fires ~at CURLOPT_TIMEOUT when the receiver sleeps past it;
 *  - connection timeout fires ~at CURLOPT_CONNECTTIMEOUT against a black-hole address;
 *  - the response body is bounded to max_response_bytes even when the receiver returns 64KB;
 *  - a real transport timeout classifies Retryable/Unknown, the worker retries within bounds and
 *    then Fails, and the delivery is NEVER left stuck in Processing (the claim is released each time).
 */

use App\Jobs\SendWebhookDeliveryJob;
use App\Models\WebhookDelivery;
use App\Models\WebhookEvent;
use App\Models\WebhookSubscription;
use App\Services\Webhooks\Dispatch\WebhookFanoutService;
use App\Services\Webhooks\Signing\WebhookSigner;
use App\Services\Webhooks\Transport\IpAddressPolicy;
use App\Services\Webhooks\Transport\SafeCurlWebhookTransport;
use App\Services\Webhooks\Transport\WebhookTransport;
use App\Services\Webhooks\WebhookDeliveryStatus;
use App\Services\Webhooks\WebhookEventEnvelope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\Apps\app\Models\App;

require_once __DIR__.'/Support/TlsE2ESupport.php';

uses(RefreshDatabase::class);

const TMO_PORT = 58444;
const TMO_HOST = 'webhook.test';
const TMO_SECRET = 'a1b2c3d4e5f60718293a4b5c6d7e8f90112233445566778899aabbccddeeff00';

beforeEach(function () {
    if (getenv('MOZIA_TLS_E2E') !== 'true') {
        $this->markTestSkipped('TLS timeout E2E test: set MOZIA_TLS_E2E=true to run.');
    }

    $this->tmoDir = sys_get_temp_dir().'/mozia-tmo-'.getmypid().'-'.Str::random(6);
    $this->tmoCerts = tlsGenerateCerts($this->tmoDir, TMO_HOST);
    $this->tmoReceiver = null;
});

afterEach(function () {
    if (isset($this->tmoReceiver) && $this->tmoReceiver !== null) {
        tlsStopReceiver($this->tmoReceiver);
    }
    if (isset($this->tmoDir) && is_dir($this->tmoDir)) {
        array_map('unlink', glob($this->tmoDir.'/*') ?: []);
        @rmdir($this->tmoDir);
    }
});

it('fires the OVERALL request timeout at ~CURLOPT_TIMEOUT (receiver sleeps past it)', function () {
    $this->tmoReceiver = tlsStartReceiver(TMO_PORT, $this->tmoCerts['valid'], 'slow', 5);

    $transport = new SafeCurlWebhookTransport(
        new LoopbackDnsResolver([TMO_HOST => ['127.0.0.1']]),
        new IpAddressPolicy(allowPrivate: true),
        ['https'],
        [TMO_PORT],
        $this->tmoCerts['ca'],
    );

    $t0 = microtime(true);
    $response = $transport->send('https://'.TMO_HOST.':'.TMO_PORT.'/slow', '{}', ['Content-Type' => 'application/json'], 3, 1, 2048);
    $elapsed = microtime(true) - $t0;

    // Fired at the 1s overall limit, well before the receiver's 5s sleep.
    expect($response->connectionError)->toBeTrue()
        ->and($response->errorReason)->toBe('timeout')
        ->and($elapsed)->toBeGreaterThanOrEqual(0.9)
        ->and($elapsed)->toBeLessThan(3.0);

    // An ambiguous timeout is classified Unknown (retried within bounds, receiver dedupes).
    $result = SendWebhookDeliveryJob::classify($response, 3600);
    expect($result->outcome->isRetryable())->toBeTrue();

    fwrite(STDERR, sprintf("\n[§6] overall timeout: limit=1s elapsed=%.2fs reason=%s\n", $elapsed, $response->errorReason));
});

it('fires the CONNECTION timeout at ~CURLOPT_CONNECTTIMEOUT against a black-hole', function () {
    // No receiver: pin the host to a non-responsive private address so the SYN is dropped.
    $transport = new SafeCurlWebhookTransport(
        new LoopbackDnsResolver([TMO_HOST => ['10.255.255.1']]),
        new IpAddressPolicy(allowPrivate: true),
        ['https'],
        [TMO_PORT],
        $this->tmoCerts['ca'],
    );

    $t0 = microtime(true);
    $response = $transport->send('https://'.TMO_HOST.':'.TMO_PORT.'/ok', '{}', ['Content-Type' => 'application/json'], 1, 10, 2048);
    $elapsed = microtime(true) - $t0;

    expect($response->connectionError)->toBeTrue()
        ->and($elapsed)->toBeGreaterThanOrEqual(0.9)
        ->and($elapsed)->toBeLessThan(4.0); // bounded by the 1s connect timeout (+ slack), never the 10s overall

    fwrite(STDERR, sprintf("\n[§6] connect timeout: limit=1s elapsed=%.2fs reason=%s\n", $elapsed, $response->errorReason));
});

it('bounds an oversized (64KB) response body to max_response_bytes', function () {
    $this->tmoReceiver = tlsStartReceiver(TMO_PORT, $this->tmoCerts['valid'], 'big');

    $transport = new SafeCurlWebhookTransport(
        new LoopbackDnsResolver([TMO_HOST => ['127.0.0.1']]),
        new IpAddressPolicy(allowPrivate: true),
        ['https'],
        [TMO_PORT],
        $this->tmoCerts['ca'],
    );

    $cap = 512;
    $response = $transport->send('https://'.TMO_HOST.':'.TMO_PORT.'/big', '{}', ['Content-Type' => 'application/json'], 3, 10, $cap);

    expect($response->connectionError)->toBeFalse()
        ->and($response->statusCode)->toBe(200)
        ->and(strlen($response->bodySnippet))->toBeLessThanOrEqual($cap);

    fwrite(STDERR, sprintf("\n[§6] response cap: limit=%dB snippet=%dB (receiver sent 65536B)\n", $cap, strlen($response->bodySnippet)));
});

it('retries a real timeout within bounds, then Fails, never stuck in Processing', function () {
    $this->tmoReceiver = tlsStartReceiver(TMO_PORT, $this->tmoCerts['valid'], 'slow', 5);

    config()->set('mozia.webhooks.max_attempts', 2);
    config()->set('mozia.webhooks.timeout', 1);
    config()->set('mozia.webhooks.connect_timeout', 2);

    app()->instance(WebhookTransport::class, new SafeCurlWebhookTransport(
        new LoopbackDnsResolver([TMO_HOST => ['127.0.0.1']]),
        new IpAddressPolicy(allowPrivate: true),
        ['https'],
        [TMO_PORT],
        $this->tmoCerts['ca'],
    ));

    $app = App::factory()->create();
    $subscription = WebhookSubscription::create([
        'app_id' => $app->id,
        'name' => 'tmo',
        'url' => 'https://'.TMO_HOST.':'.TMO_PORT.'/slow',
        'events' => ['record.created'],
        'collection_id' => null,
        'enabled' => true,
        'signing_secret' => ['secret' => TMO_SECRET],
        'secret_version' => 1,
    ]);
    $event = WebhookEvent::create([
        'event_id' => (string) Str::ulid(),
        'app_id' => $app->id,
        'type' => 'record.created',
        'schema_version' => 1,
        'resource_type' => 'record',
        'resource_id' => '9',
        'collection_id' => null,
        'occurred_at' => now(),
        'payload' => [],
        'dispatched_at' => now(),
    ]);

    $ids = app(WebhookFanoutService::class)->fanOut($event);
    $deliveryId = $ids[0];

    $run = function () use ($deliveryId) {
        (new SendWebhookDeliveryJob($deliveryId))->handle(
            app(WebhookTransport::class),
            new WebhookSigner,
            new WebhookEventEnvelope,
        );

        return WebhookDelivery::findOrFail($deliveryId);
    };

    // Attempt 1: a real TLS timeout → RetryPending, claim released (NOT stuck Processing).
    $first = $run();
    expect($first->status)->toBe(WebhookDeliveryStatus::RetryPending)
        ->and($first->claimed_by)->toBeNull()
        ->and($first->claimed_at)->toBeNull()
        ->and((int) $first->attempts)->toBe(1);

    // Make it due and run the final attempt → bounded attempts exhausted → Failed, claim released.
    WebhookDelivery::whereKey($deliveryId)->update(['next_attempt_at' => now()->subMinute()]);
    $second = $run();
    expect($second->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($second->claimed_by)->toBeNull()
        ->and($second->claimed_at)->toBeNull()
        ->and((int) $second->attempts)->toBe(2);

    // No permanently-stuck Processing row exists.
    expect(WebhookDelivery::where('status', WebhookDeliveryStatus::Processing->value)->count())->toBe(0);

    fwrite(STDERR, "\n[§6] retry bound: attempt1=RetryPending(claim released) -> attempt2=Failed(max=2), no stuck Processing\n");
});
