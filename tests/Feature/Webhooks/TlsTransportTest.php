<?php

/*
 * §5 — LIVE TLS certificate validation against a controlled disposable HTTPS receiver on 127.0.0.1,
 * driving the REAL SafeCurlWebhookTransport (never a fake). Gated behind MOZIA_TLS_E2E=true so the
 * normal suite (which has no receiver) stays green.
 *
 * Proven LIVE, end to end over real TLS:
 *  - a self-signed / untrusted certificate is REJECTED (connection fails; delivery is NOT Delivered);
 *  - a hostname-mismatch certificate (SAN != connected host) is REJECTED;
 *  - a certificate signed by a TRUSTED test CA is ACCEPTED — the trust is supplied through a narrow,
 *    test-scoped CURLOPT_CAINFO seam (config mozia.webhooks.ca_bundle) that defaults to the system
 *    trust store in production and NEVER disables verification;
 *  - the SAME valid certificate is REJECTED under the production default (system CAs), proving the
 *    seam does not weaken production;
 *  - correct SNI/hostname verification holds under CURLOPT_RESOLVE IP-pinning to 127.0.0.1;
 *  - a 302 is NOT followed over TLS (returned verbatim, classified Permanent);
 *  - an ambient HTTPS proxy is ignored (CURLOPT_PROXY='').
 *
 * TLS verification is NEVER disabled to make a case pass: the reject cases fail precisely because the
 * real transport verifies the peer and hostname.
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

const TLS_PORT = 58443;
const TLS_HOST = 'webhook.test';
const TLS_SECRET = 'a1b2c3d4e5f60718293a4b5c6d7e8f90112233445566778899aabbccddeeff00';

beforeEach(function () {
    if (getenv('MOZIA_TLS_E2E') !== 'true') {
        $this->markTestSkipped('TLS E2E test: set MOZIA_TLS_E2E=true to run.');
    }

    $this->tlsDir = sys_get_temp_dir().'/mozia-tls-'.getmypid().'-'.Str::random(6);
    $this->tlsCerts = tlsGenerateCerts($this->tlsDir, TLS_HOST);
    $this->tlsReceiver = null;
});

afterEach(function () {
    if (isset($this->tlsReceiver) && $this->tlsReceiver !== null) {
        tlsStopReceiver($this->tlsReceiver);
    }
    if (isset($this->tlsDir) && is_dir($this->tlsDir)) {
        array_map('unlink', glob($this->tlsDir.'/*') ?: []);
        @rmdir($this->tlsDir);
    }
});

/**
 * Build the REAL transport pinned to 127.0.0.1 for TLS_HOST, trusting $caBundle (null = system CAs).
 * Verification stays fully on; only the trusted-root set and the pinned address change.
 */
function tlsTransport(?string $caBundle): SafeCurlWebhookTransport
{
    return new SafeCurlWebhookTransport(
        new LoopbackDnsResolver([TLS_HOST => ['127.0.0.1']]),
        new IpAddressPolicy(allowPrivate: true),
        ['https'],
        [TLS_PORT],
        $caBundle,
    );
}

function tlsSend(SafeCurlWebhookTransport $t, string $path = '/ok')
{
    return $t->send(
        'https://'.TLS_HOST.':'.TLS_PORT.$path,
        '{"ping":1}',
        ['Content-Type' => 'application/json'],
        3,
        5,
        2048,
    );
}

/** Full real-worker delivery over TLS to the snapshot url, using the given transport. */
function tlsDeliver(SafeCurlWebhookTransport $transport, string $path): WebhookDelivery
{
    app()->instance(WebhookTransport::class, $transport);

    $app = App::factory()->create();
    $subscription = WebhookSubscription::create([
        'app_id' => $app->id,
        'name' => 'tls-e2e',
        'url' => 'https://'.TLS_HOST.':'.TLS_PORT.$path,
        'events' => ['record.created'],
        'collection_id' => null,
        'enabled' => true,
        'signing_secret' => ['secret' => TLS_SECRET],
        'secret_version' => 1,
    ]);
    $event = WebhookEvent::create([
        'event_id' => (string) Str::ulid(),
        'app_id' => $app->id,
        'type' => 'record.created',
        'schema_version' => 1,
        'resource_type' => 'record',
        'resource_id' => '7',
        'collection_id' => null,
        'occurred_at' => now(),
        'payload' => [],
        'dispatched_at' => now(),
    ]);

    $ids = app(WebhookFanoutService::class)->fanOut($event);
    (new SendWebhookDeliveryJob($ids[0]))->handle(
        app(WebhookTransport::class),
        new WebhookSigner,
        new WebhookEventEnvelope,
    );

    return WebhookDelivery::findOrFail($ids[0]);
}

it('ACCEPTS a certificate signed by the trusted test CA (live 200)', function () {
    $this->tlsReceiver = tlsStartReceiver(TLS_PORT, $this->tlsCerts['valid'], 'ok');

    $response = tlsSend(tlsTransport($this->tlsCerts['ca']));

    expect($response->connectionError)->toBeFalse()
        ->and($response->statusCode)->toBe(200)
        ->and($response->errorReason)->toBeNull();

    // And the full worker records it Delivered over real TLS.
    $delivery = tlsDeliver(tlsTransport($this->tlsCerts['ca']), '/ok');
    expect($delivery->status)->toBe(WebhookDeliveryStatus::Delivered)
        ->and($delivery->last_status_code)->toBe(200);
});

it('REJECTS an untrusted self-signed certificate (no delivery)', function () {
    $this->tlsReceiver = tlsStartReceiver(TLS_PORT, $this->tlsCerts['selfsigned'], 'ok');

    // Trusting the test CA does not help: the receiver presents a self-signed leaf outside that chain.
    $response = tlsSend(tlsTransport($this->tlsCerts['ca']));

    expect($response->connectionError)->toBeTrue()
        ->and($response->statusCode)->toBeNull()
        ->and($response->errorReason)->toBe('tls_error');

    $delivery = tlsDeliver(tlsTransport($this->tlsCerts['ca']), '/ok');
    expect($delivery->status)->not->toBe(WebhookDeliveryStatus::Delivered);
});

it('REJECTS a hostname-mismatch certificate (SAN != connected host)', function () {
    $this->tlsReceiver = tlsStartReceiver(TLS_PORT, $this->tlsCerts['mismatch'], 'ok');

    // Cert is CA-signed and trusted, but its SAN is wrong.invalid while we connect as webhook.test.
    $response = tlsSend(tlsTransport($this->tlsCerts['ca']));

    expect($response->connectionError)->toBeTrue()
        ->and($response->statusCode)->toBeNull()
        ->and($response->errorReason)->toBe('tls_error');
});

it('REJECTS the valid cert under the production default (system CA store)', function () {
    $this->tlsReceiver = tlsStartReceiver(TLS_PORT, $this->tlsCerts['valid'], 'ok');

    // caBundle null = exactly the production default (system trust store). The test CA is not in it.
    $response = tlsSend(tlsTransport(null));

    expect($response->connectionError)->toBeTrue()
        ->and($response->errorReason)->toBe('tls_error');
});

it('does NOT follow a 302 over TLS (returned verbatim, Permanent)', function () {
    $this->tlsReceiver = tlsStartReceiver(TLS_PORT, $this->tlsCerts['valid'], 'redirect');

    $response = tlsSend(tlsTransport($this->tlsCerts['ca']), '/redirect');
    expect($response->connectionError)->toBeFalse()
        ->and($response->statusCode)->toBe(302);

    $delivery = tlsDeliver(tlsTransport($this->tlsCerts['ca']), '/redirect');
    expect($delivery->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($delivery->last_status_code)->toBe(302);
});

it('ignores an ambient HTTPS proxy (CURLOPT_PROXY empty)', function () {
    $this->tlsReceiver = tlsStartReceiver(TLS_PORT, $this->tlsCerts['valid'], 'ok');

    // A bogus proxy would break the request if honoured; the transport must ignore it.
    putenv('HTTPS_PROXY=http://127.0.0.1:9');
    putenv('https_proxy=http://127.0.0.1:9');
    try {
        $response = tlsSend(tlsTransport($this->tlsCerts['ca']));
    } finally {
        putenv('HTTPS_PROXY');
        putenv('https_proxy');
    }

    expect($response->connectionError)->toBeFalse()
        ->and($response->statusCode)->toBe(200);
});
