<?php

/*
 * Push-01 provider contract tests.
 *
 * WRITTEN, NOT EXECUTED in this implementation phase (static-checks-only; see the task
 * restrictions). These are mock-based protocol/classification tests — they are NOT, and must not
 * be represented as, real FCM/APNs acceptance (which requires owner credentials and real devices).
 */

use App\Services\Push\ApnsProvider;
use App\Services\Push\FcmProvider;
use App\Services\Push\PushPayload;
use App\Services\Push\PushProviderCredentials;
use App\Services\Push\PushProviderOutcome;
use App\Services\Push\Support\Jwt;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Modules\Apps\app\Models\Installation;

function fcmCreds(): PushProviderCredentials
{
    // A throwaway RSA key generated at test time — never a real service account.
    $res = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($res, $pem);

    return new PushProviderCredentials('fcm', 'production', 1,
        ['client_email' => 'svc@example.iam.gserviceaccount.com', 'private_key' => $pem, 'token_uri' => 'https://oauth2.googleapis.com/token'],
        ['project_id' => 'demo-project']);
}

function apnsCreds(): PushProviderCredentials
{
    $res = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    openssl_pkey_export($res, $pem);

    return new PushProviderCredentials('apns', 'sandbox', 1,
        ['p8_key' => $pem], ['key_id' => 'ABC123DEFG', 'team_id' => 'TEAM123456', 'bundle_id' => 'com.example.app']);
}

function fakeInstallation(string $token, string $type): Installation
{
    $i = new Installation;
    $i->id = 1;
    $i->device_token = $token;
    $i->push_type = $type;

    return $i;
}

it('signs an ES256 JWT with a raw 64-byte signature (not DER)', function () {
    $res = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    openssl_pkey_export($res, $pem);
    $jwt = Jwt::es256(['iss' => 'TEAM', 'iat' => time()], $pem, 'KID');
    [$h, $c, $sig] = explode('.', $jwt);
    $raw = base64_decode(strtr($sig, '-_', '+/'));
    expect(strlen($raw))->toBe(64) // R(32) || S(32)
        ->and(json_decode(base64_decode(strtr($h, '-_', '+/')), true)['alg'])->toBe('ES256');
});

it('FCM: a 200 is Accepted and carries the provider message name', function () {
    Cache::flush();
    Http::fake([
        '*oauth2*' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
        '*messages:send' => Http::response(['name' => 'projects/demo/messages/1:abc'], 200),
    ]);
    $r = (new FcmProvider)->send(fakeInstallation('dev', 'fcm'), new PushPayload('t', 'b'), fcmCreds());
    expect($r->outcome)->toBe(PushProviderOutcome::Accepted)
        ->and($r->providerMessageId)->toBe('projects/demo/messages/1:abc');
});

it('FCM: UNREGISTERED is InvalidToken; 503 is Retryable; 401 is PermanentFailure', function () {
    Cache::flush();
    // Repeated Http::fake() calls with the same URL pattern APPEND stubs and the FIRST match wins,
    // so a single sequence (one response per request, in order) is the correct way to vary the
    // messages:send reply across three sends.
    Http::fake([
        '*oauth2*' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
        '*messages:send' => Http::sequence()
            ->push(['error' => ['status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]], 404)
            ->push(['error' => ['status' => 'UNAVAILABLE']], 503)
            ->push(['error' => ['status' => 'UNAUTHENTICATED']], 401),
    ]);

    expect((new FcmProvider)->send(fakeInstallation('d', 'fcm'), new PushPayload('t', 'b'), fcmCreds())->outcome)->toBe(PushProviderOutcome::InvalidToken);
    expect((new FcmProvider)->send(fakeInstallation('d', 'fcm'), new PushPayload('t', 'b'), fcmCreds())->outcome)->toBe(PushProviderOutcome::Retryable);
    expect((new FcmProvider)->send(fakeInstallation('d', 'fcm'), new PushPayload('t', 'b'), fcmCreds())->outcome)->toBe(PushProviderOutcome::PermanentFailure);
})->with([1]);

it('APNs: 200 Accepted; 410 InvalidToken; 429 Retryable; 403 PermanentFailure; 413 PermanentFailure', function () {
    Cache::flush();
    // One response per request, in order (see the FCM note: repeated same-pattern fakes do not vary).
    Http::fake([
        '*push.apple.com*' => Http::sequence()
            ->push('', 200, ['apns-id' => 'xyz'])
            ->push(['reason' => 'Unregistered'], 410)
            ->push(['reason' => 'TooManyRequests'], 429)
            ->push(['reason' => 'ExpiredProviderToken'], 403)
            ->push(['reason' => 'PayloadTooLarge'], 413),
    ]);

    expect((new ApnsProvider)->send(fakeInstallation('d', 'apns'), new PushPayload('t', 'b'), apnsCreds())->outcome)->toBe(PushProviderOutcome::Accepted);
    expect((new ApnsProvider)->send(fakeInstallation('d', 'apns'), new PushPayload('t', 'b'), apnsCreds())->outcome)->toBe(PushProviderOutcome::InvalidToken);
    expect((new ApnsProvider)->send(fakeInstallation('d', 'apns'), new PushPayload('t', 'b'), apnsCreds())->outcome)->toBe(PushProviderOutcome::Retryable);
    expect((new ApnsProvider)->send(fakeInstallation('d', 'apns'), new PushPayload('t', 'b'), apnsCreds())->outcome)->toBe(PushProviderOutcome::PermanentFailure);
    expect((new ApnsProvider)->send(fakeInstallation('d', 'apns'), new PushPayload('t', 'b'), apnsCreds())->outcome)->toBe(PushProviderOutcome::PermanentFailure);
})->with([1]);

it('a transport exception is Unknown, never a confirmed failure', function () {
    Cache::flush();
    Http::fake([
        '*oauth2*' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
        '*messages:send' => fn () => throw new ConnectionException('timeout'),
    ]);
    // The provider swallows the transport error and reports Unknown (ambiguous), never a confirmed
    // failure — so the delivery is retried within bounds rather than marked failed.
    expect((new FcmProvider)->send(fakeInstallation('d', 'fcm'), new PushPayload('t', 'b'), fcmCreds())->outcome)->toBe(PushProviderOutcome::Unknown);
});
