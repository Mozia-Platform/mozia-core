<?php

namespace App\Services\Push;

use App\Services\Push\Support\Jwt;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Modules\Apps\app\Models\Installation;
use Throwable;

/**
 * Firebase Cloud Messaging over the **HTTP v1 API** (the legacy `/fcm/send` + server-key flow
 * was removed by Google in 2024 and is NOT used here).
 *
 * Auth: a service-account assertion (RS256 JWT) is exchanged for a short-lived OAuth2 access
 * token, cached per app+config-version until shortly before expiry. Credentials are resolved
 * per app; there is no global key and no fallback to another app's credentials.
 */
class FcmProvider implements PushProviderInterface
{
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    private const TIMEOUT = 10;

    public function supports(): string
    {
        return 'fcm';
    }

    public function send(Installation $installation, PushPayload $payload, PushProviderCredentials $credentials): PushResult
    {
        $projectId = (string) $credentials->metadataValue('project_id', '');
        if ($projectId === '') {
            return PushResult::permanent(null, 'fcm_missing_project_id');
        }

        try {
            $token = $this->accessToken($credentials);
        } catch (Throwable $e) {
            // An auth-token failure is retryable (transient network to Google's token endpoint)
            // unless the key itself is bad; we treat it as retryable and log only the class.
            Log::warning('FCM access-token acquisition failed', ['exception' => $e::class]);

            return PushResult::retryable(null, 'fcm_token_error');
        }

        $message = [
            'message' => [
                'token' => $installation->device_token,
                'notification' => ['title' => $payload->title, 'body' => $payload->body],
            ],
        ];
        if ($payload->data !== []) {
            // FCM v1 data values must be strings.
            $message['message']['data'] = array_map(static fn ($v): string => is_scalar($v) ? (string) $v : json_encode($v), $payload->data);
        }

        try {
            $response = Http::withToken($token)
                ->timeout(self::TIMEOUT)
                ->acceptJson()
                ->post("https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send", $message);
        } catch (Throwable $e) {
            // The request may or may not have reached FCM — ambiguous, not a confirmed failure.
            Log::warning('FCM transport error', ['exception' => $e::class]);

            return PushResult::unknown('fcm_transport_error');
        }

        return $this->classify($response->status(), $response->json() ?? []);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function classify(int $status, array $body): PushResult
    {
        if ($status >= 200 && $status < 300) {
            $name = is_string($body['name'] ?? null) ? $body['name'] : null;

            return PushResult::accepted($name, $status);
        }

        // FCM v1 errors carry an ErrorCode in error.details[].errorCode or error.status.
        $errorStatus = (string) data_get($body, 'error.status', '');
        $errorCode = '';
        foreach ((array) data_get($body, 'error.details', []) as $detail) {
            if (is_array($detail) && isset($detail['errorCode'])) {
                $errorCode = (string) $detail['errorCode'];
            }
        }
        $code = $errorCode !== '' ? $errorCode : $errorStatus;

        if (in_array($code, ['UNREGISTERED', 'NOT_FOUND', 'INVALID_ARGUMENT'], true) && $this->tokenRelated($code, $status)) {
            return PushResult::invalidToken($status, $code);
        }
        if ($status === 404 || $code === 'UNREGISTERED') {
            return PushResult::invalidToken($status, $code ?: 'unregistered');
        }
        if ($status === 429 || $status >= 500 || in_array($code, ['UNAVAILABLE', 'INTERNAL', 'QUOTA_EXCEEDED'], true)) {
            return PushResult::retryable($status, $code ?: 'fcm_temporary');
        }
        if ($status === 401 || $status === 403) {
            return PushResult::permanent($status, $code ?: 'fcm_auth');
        }

        return PushResult::permanent($status, $code ?: 'fcm_error');
    }

    private function tokenRelated(string $code, int $status): bool
    {
        // INVALID_ARGUMENT is only token-related when the token field is rejected; a 400 for a
        // bad payload is a permanent (not invalid-token) failure. Conservative: only UNREGISTERED
        // / NOT_FOUND / 404 are treated as a dead token here; INVALID_ARGUMENT stays permanent.
        return $code === 'UNREGISTERED' || $code === 'NOT_FOUND' || $status === 404;
    }

    private function accessToken(PushProviderCredentials $credentials): string
    {
        $cacheKey = "mozia:fcm:token:{$credentials->provider}:v{$credentials->configVersion}:".sha1((string) $credentials->metadataValue('project_id'));

        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $clientEmail = (string) $credentials->secretValue('client_email', '');
        $privateKey = (string) $credentials->secretValue('private_key', '');
        $tokenUri = (string) $credentials->secretValue('token_uri', 'https://oauth2.googleapis.com/token');
        if ($clientEmail === '' || $privateKey === '') {
            throw new \RuntimeException('FCM service-account is missing client_email/private_key.');
        }

        $now = time();
        $assertion = Jwt::rs256([
            'iss' => $clientEmail,
            'scope' => self::SCOPE,
            'aud' => $tokenUri,
            'iat' => $now,
            'exp' => $now + 3600,
        ], $privateKey);

        $response = Http::asForm()->timeout(self::TIMEOUT)->post($tokenUri, [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $assertion,
        ]);

        $accessToken = (string) $response->json('access_token', '');
        if (! $response->successful() || $accessToken === '') {
            throw new \RuntimeException('FCM OAuth2 token exchange failed.');
        }

        $expiresIn = (int) $response->json('expires_in', 3600);
        Cache::put($cacheKey, $accessToken, max(60, $expiresIn - 60));

        return $accessToken;
    }
}
