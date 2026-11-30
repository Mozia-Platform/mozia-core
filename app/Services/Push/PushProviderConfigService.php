<?php

namespace App\Services\Push;

use App\Models\PushProviderConfig;
use App\Services\Push\Support\Jwt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Modules\Apps\app\Models\App;
use Throwable;

/**
 * Manage per-app push provider configuration (Push-02): create/replace, validate, rotate,
 * enable/disable, delete. Secrets are write-only: callers pass secret material in; nothing here
 * returns it. `version` is bumped whenever the secret changes so cached provider tokens are
 * invalidated. Secret material is never logged.
 */
class PushProviderConfigService
{
    /**
     * Create or replace an app's configuration for a provider+environment. Bumps the version when
     * the secret changes (rotation), so the FCM/APNs token caches keyed on the version expire.
     *
     * @param  array<string, mixed>  $secret    FCM: service-account fields; APNs: {p8_key}
     * @param  array<string, mixed>  $metadata  FCM: {project_id}; APNs: {team_id,key_id,bundle_id}
     */
    public function put(App $app, string $provider, string $environment, array $secret, array $metadata): PushProviderConfig
    {
        $config = PushProviderConfig::query()->firstOrNew([
            'app_id' => $app->id,
            'provider' => $provider,
            'environment' => $environment,
        ]);

        $secretChanged = ! $config->exists || ($config->credentials !== $secret);
        $config->credentials = $secret;   // encrypted by the model cast
        $config->metadata = $metadata;
        if ($secretChanged) {
            $config->version = (int) ($config->version ?? 0) + 1;
            $config->validated_at = null; // must be re-validated after a secret change
        }
        if (! $config->exists) {
            $config->enabled = false; // disabled by default until validated and explicitly enabled
        }
        $config->save();

        return $config;
    }

    /**
     * Rotate only the secret (keep metadata/environment), bumping the version.
     *
     * @param  array<string, mixed>  $secret
     */
    public function rotate(PushProviderConfig $config, array $secret): PushProviderConfig
    {
        $config->credentials = $secret;
        $config->version = (int) $config->version + 1;
        $config->validated_at = null;
        $config->save();

        return $config;
    }

    public function setEnabled(PushProviderConfig $config, bool $enabled): PushProviderConfig
    {
        $config->enabled = $enabled;
        $config->save();

        return $config;
    }

    public function delete(PushProviderConfig $config): void
    {
        $config->delete();
    }

    /**
     * A dry-run credential handshake that performs NO send: FCM mints an OAuth2 token from the
     * service account; APNs signs a provider token (verifying the .p8 parses). Sets validated_at
     * on success. Never logs secret material.
     */
    public function validate(PushProviderConfig $config): bool
    {
        try {
            $credentials = $config->toCredentials();
            $ok = $config->provider === 'fcm'
                ? $this->validateFcm($credentials)
                : $this->validateApns($credentials);

            if ($ok) {
                $config->validated_at = now();
                $config->save();
            }

            return $ok;
        } catch (Throwable $e) {
            Log::warning('Push config validation failed', [
                'app_id' => $config->app_id,
                'provider' => $config->provider,
                'exception' => $e::class,
            ]);

            return false;
        }
    }

    private function validateFcm(PushProviderCredentials $c): bool
    {
        $clientEmail = (string) $c->secretValue('client_email', '');
        $privateKey = (string) $c->secretValue('private_key', '');
        $tokenUri = (string) $c->secretValue('token_uri', 'https://oauth2.googleapis.com/token');
        if ($clientEmail === '' || $privateKey === '' || (string) $c->metadataValue('project_id', '') === '') {
            return false;
        }
        $now = time();
        $assertion = Jwt::rs256([
            'iss' => $clientEmail,
            'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud' => $tokenUri,
            'iat' => $now,
            'exp' => $now + 3600,
        ], $privateKey);
        $response = Http::asForm()->timeout(10)->post($tokenUri, [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $assertion,
        ]);

        return $response->successful() && (string) $response->json('access_token', '') !== '';
    }

    private function validateApns(PushProviderCredentials $c): bool
    {
        $keyId = (string) $c->metadataValue('key_id', '');
        $teamId = (string) $c->metadataValue('team_id', '');
        $p8 = (string) $c->secretValue('p8_key', '');
        if ($keyId === '' || $teamId === '' || $p8 === '' || (string) $c->metadataValue('bundle_id', '') === '') {
            return false;
        }
        // Signing succeeds only if the .p8 parses as an EC key — a local, send-free check.
        Jwt::es256(['iss' => $teamId, 'iat' => time()], $p8, $keyId);

        return true;
    }
}
