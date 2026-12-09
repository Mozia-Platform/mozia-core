<?php

/*
 * §9 signing protocol — deterministic HMAC-SHA256 known-answer vectors, round-trip verification and
 * negative (wrong-secret) cases. WRITTEN, NOT EXECUTED in this static-checks-only phase.
 *
 * The known-answer digest below was derived independently with OpenSSL over the exact signed
 * material (message = "{timestamp}.{rawBody}", key = the raw bytes of the hex secret):
 *   printf '%s' '1700000000.{"id":"evt_01","type":"record.created"}' \
 *     | openssl dgst -sha256 -mac HMAC -macopt hexkey:<SECRET_HEX>
 */

use App\Services\Webhooks\Signing\WebhookSigner;

const VECTOR_SECRET = '00112233445566778899aabbccddeeff00112233445566778899aabbccddeeff';
const VECTOR_TIMESTAMP = 1700000000;
const VECTOR_BODY = '{"id":"evt_01","type":"record.created"}';
const VECTOR_HMAC = 'b68a8e4d071e22389f9c711c11bfca5bcab73c3a8a5f21ef1767368d5aab88a3';

it('produces the exact documented v1 signature for a known vector', function () {
    $signer = new WebhookSigner;

    expect($signer->sign(VECTOR_SECRET, VECTOR_TIMESTAMP, VECTOR_BODY))
        ->toBe('v1='.VECTOR_HMAC);
});

it('signs over "{timestamp}.{rawBody}" with the hex secret decoded to raw bytes', function () {
    // Independent reconstruction of the contract: the key is the RAW bytes of the hex secret, the
    // message is timestamp, a dot, then the exact body.
    $expected = 'v1='.hash_hmac('sha256', VECTOR_TIMESTAMP.'.'.VECTOR_BODY, hex2bin(VECTOR_SECRET));

    expect((new WebhookSigner)->sign(VECTOR_SECRET, VECTOR_TIMESTAMP, VECTOR_BODY))
        ->toBe($expected);
});

it('round-trips verify() for a correct signature', function () {
    $signer = new WebhookSigner;
    $sig = $signer->sign(VECTOR_SECRET, VECTOR_TIMESTAMP, VECTOR_BODY);

    expect($signer->verify(VECTOR_SECRET, VECTOR_TIMESTAMP, VECTOR_BODY, $sig))->toBeTrue();
});

it('rejects a signature made with the wrong secret', function () {
    $signer = new WebhookSigner;
    $sig = $signer->sign(VECTOR_SECRET, VECTOR_TIMESTAMP, VECTOR_BODY);
    $wrongSecret = str_repeat('ab', 32);

    expect($signer->verify($wrongSecret, VECTOR_TIMESTAMP, VECTOR_BODY, $sig))->toBeFalse();
});

it('rejects when the timestamp or body differs (tamper detection)', function () {
    $signer = new WebhookSigner;
    $sig = $signer->sign(VECTOR_SECRET, VECTOR_TIMESTAMP, VECTOR_BODY);

    expect($signer->verify(VECTOR_SECRET, VECTOR_TIMESTAMP + 1, VECTOR_BODY, $sig))->toBeFalse()
        ->and($signer->verify(VECTOR_SECRET, VECTOR_TIMESTAMP, VECTOR_BODY.' ', $sig))->toBeFalse();
});

it('generates a 64-char hex secret (32 random bytes)', function () {
    $secret = (new WebhookSigner)->generateSecret();

    expect($secret)->toMatch('/^[0-9a-f]{64}$/');
});
