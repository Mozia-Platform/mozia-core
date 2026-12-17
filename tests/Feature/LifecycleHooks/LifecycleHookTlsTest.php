<?php

/*
 * LIVE TLS validation for the Lifecycle Hooks BEFORE-hook transport path (exchange()), against a
 * controlled disposable HTTPS receiver on 127.0.0.1, driving the REAL SafeCurlWebhookTransport.
 * Gated behind MOZIA_TLS_E2E=true. exchange() shares one execute()/TLS path with send() (proven by
 * the webhooks TLS suite); this asserts the before-hook path verifies the peer+hostname identically:
 * a trusted-CA cert is accepted, an untrusted/self-signed cert is rejected, a hostname mismatch is
 * rejected, and the same valid cert is rejected under the production default (system CAs) — the
 * test-scoped CA seam never disables verification.
 */

use App\Services\Webhooks\Transport\IpAddressPolicy;
use App\Services\Webhooks\Transport\SafeCurlWebhookTransport;
use Illuminate\Support\Str;

require_once __DIR__.'/../Webhooks/Support/TlsE2ESupport.php';

const LH_TLS_PORT = 58444;
const LH_TLS_HOST = 'lifecycle-hook.test';

beforeEach(function () {
    if (getenv('MOZIA_TLS_E2E') !== 'true') {
        $this->markTestSkipped('Lifecycle TLS E2E: set MOZIA_TLS_E2E=true to run.');
    }
    $this->tlsDir = sys_get_temp_dir().'/mozia-lh-tls-'.getmypid().'-'.Str::random(6);
    $this->tlsCerts = tlsGenerateCerts($this->tlsDir, LH_TLS_HOST);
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

function lhTlsTransport(?string $caBundle): SafeCurlWebhookTransport
{
    return new SafeCurlWebhookTransport(
        new LoopbackDnsResolver([LH_TLS_HOST => ['127.0.0.1']]),
        new IpAddressPolicy(allowPrivate: true),
        ['https'],
        [LH_TLS_PORT],
        $caBundle,
    );
}

function lhExchange(SafeCurlWebhookTransport $t)
{
    return $t->exchange(
        'https://'.LH_TLS_HOST.':'.LH_TLS_PORT.'/allow',
        '{"ping":1}',
        ['Content-Type' => 'application/json'],
        3, 5, 65536,
    );
}

it('accepts a trusted-CA certificate on the before-hook exchange path', function () {
    $this->tlsReceiver = tlsStartReceiver(LH_TLS_PORT, $this->tlsCerts['valid'], 'ok', 3, $this->tlsDir.'/r.log');
    $resp = lhExchange(lhTlsTransport($this->tlsCerts['ca']));
    expect($resp->connectionError)->toBeFalse();
    expect($resp->statusCode)->toBe(200);
});

it('rejects an untrusted self-signed certificate (fail-closed at the transport)', function () {
    $this->tlsReceiver = tlsStartReceiver(LH_TLS_PORT, $this->tlsCerts['selfsigned'], 'ok', 3, $this->tlsDir.'/r.log');
    $resp = lhExchange(lhTlsTransport($this->tlsCerts['ca'])); // trust our CA, but cert is self-signed
    expect($resp->connectionError)->toBeTrue();
    expect($resp->statusCode)->toBeNull();
});

it('rejects a hostname-mismatch certificate', function () {
    $this->tlsReceiver = tlsStartReceiver(LH_TLS_PORT, $this->tlsCerts['mismatch'], 'ok', 3, $this->tlsDir.'/r.log');
    $resp = lhExchange(lhTlsTransport($this->tlsCerts['ca']));
    expect($resp->connectionError)->toBeTrue();
});

it('rejects the same valid certificate under the production default (system CAs) — seam does not weaken prod', function () {
    $this->tlsReceiver = tlsStartReceiver(LH_TLS_PORT, $this->tlsCerts['valid'], 'ok', 3, $this->tlsDir.'/r.log');
    $resp = lhExchange(lhTlsTransport(null)); // no test CA bundle → system trust store
    expect($resp->connectionError)->toBeTrue();
});
