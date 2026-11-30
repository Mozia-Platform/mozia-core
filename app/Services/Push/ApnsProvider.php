<?php

namespace App\Services\Push;

use App\Services\Push\Support\Jwt;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Modules\Apps\app\Models\Installation;
use Throwable;

/**
 * Apple Push Notification service over **HTTP/2** with **ES256 provider-token** authentication
 * (the `.p8` signing key). The previous implementation sent no authorization header and did not
 * negotiate HTTP/2, so it could never authenticate — this is a rebuild, not a tweak.
 *
 * The provider token (JWT) is reused for ~40 minutes (Apple requires refresh between 20 and 60
 * minutes) and cached per app+config-version. Credentials are resolved per app.
 */
class ApnsProvider implements PushProviderInterface
{
    private const TIMEOUT = 10;

    private const TOKEN_TTL = 2400; // 40 minutes, within Apple's 20–60 minute window

    public function supports(): string
    {
        return 'apns';
    }

    public function send(Installation $installation, PushPayload $payload, PushProviderCredentials $credentials): PushResult
    {
        $topic = (string) $credentials->metadataValue('bundle_id', '');
        if ($topic === '') {
            return PushResult::permanent(null, 'apns_missing_bundle_id');
        }

        try {
            $providerToken = $this->providerToken($credentials);
        } catch (Throwable $e) {
            Log::warning('APNs provider-token generation failed', ['exception' => $e::class]);

            return PushResult::permanent(null, 'apns_token_error'); // a bad .p8 is permanent, not retryable
        }

        $host = $credentials->environment === 'production'
            ? 'https://api.push.apple.com'
            : 'https://api.sandbox.push.apple.com';

        $body = ['aps' => ['alert' => ['title' => $payload->title, 'body' => $payload->body], 'sound' => 'default']];
        if ($payload->data !== []) {
            $body = array_merge($body, ['data' => $payload->data]);
        }

        try {
            $response = Http::withOptions(['version' => 2.0]) // force HTTP/2 (required by APNs)
                ->withHeaders([
                    'authorization' => "bearer {$providerToken}",
                    'apns-topic' => $topic,
                    'apns-push-type' => 'alert',
                    'apns-priority' => '10',
                ])
                ->timeout(self::TIMEOUT)
                ->withBody(json_encode($body, JSON_THROW_ON_ERROR), 'application/json')
                ->post("{$host}/3/device/{$installation->device_token}");
        } catch (Throwable $e) {
            Log::warning('APNs transport error', ['exception' => $e::class]);

            return PushResult::unknown('apns_transport_error');
        }

        return $this->classify($response->status(), $response->header('apns-id') ?: null, $response->json() ?? []);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function classify(int $status, ?string $apnsId, array $body): PushResult
    {
        if ($status === 200) {
            return PushResult::accepted($apnsId, $status);
        }

        $reason = is_string($body['reason'] ?? null) ? $body['reason'] : '';

        // 410 Unregistered, or 400 BadDeviceToken / DeviceTokenNotForTopic → the token is dead.
        if ($status === 410 || in_array($reason, ['Unregistered', 'BadDeviceToken', 'DeviceTokenNotForTopic'], true)) {
            return PushResult::invalidToken($status, $reason ?: 'unregistered');
        }
        if ($status === 429 || $status >= 500 || $reason === 'TooManyRequests' || $reason === 'IdleTimeout') {
            return PushResult::retryable($status, $reason ?: 'apns_temporary');
        }
        if ($status === 403 || in_array($reason, ['ExpiredProviderToken', 'InvalidProviderToken', 'MissingProviderToken'], true)) {
            return PushResult::permanent($status, $reason ?: 'apns_auth');
        }
        if ($status === 413 || $reason === 'PayloadTooLarge') {
            return PushResult::permanent($status, 'payload_too_large');
        }

        return PushResult::permanent($status, $reason ?: 'apns_error');
    }

    private function providerToken(PushProviderCredentials $credentials): string
    {
        $keyId = (string) $credentials->metadataValue('key_id', '');
        $teamId = (string) $credentials->metadataValue('team_id', '');
        $privateKey = (string) $credentials->secretValue('p8_key', '');
        if ($keyId === '' || $teamId === '' || $privateKey === '') {
            throw new \RuntimeException('APNs config is missing key_id/team_id/p8_key.');
        }

        $cacheKey = "mozia:apns:token:v{$credentials->configVersion}:".sha1($keyId.$teamId);
        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $jwt = Jwt::es256(['iss' => $teamId, 'iat' => time()], $privateKey, $keyId);
        Cache::put($cacheKey, $jwt, self::TOKEN_TTL);

        return $jwt;
    }
}
