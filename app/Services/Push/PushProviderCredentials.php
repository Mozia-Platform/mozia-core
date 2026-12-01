<?php

namespace App\Services\Push;

/**
 * The decrypted, per-app credentials a provider needs for one send, resolved at execution time
 * from the app's `push_provider_configs` row. This object is constructed inside the worker from
 * the encrypted store and is never serialised into a queue payload, log, or exception — jobs
 * carry only identifiers (notification/delivery/config ids), and the worker resolves this.
 */
final class PushProviderCredentials
{
    /**
     * @param  'sandbox'|'production'  $environment
     * @param  array<string, mixed>  $secret  Provider-specific secret material (service-account JSON for FCM; .p8 key + key id for APNs). Never logged.
     * @param  array<string, mixed>  $metadata  Non-secret config (FCM project id; APNs team id / bundle id). Safe to log.
     */
    public function __construct(
        public readonly string $provider,
        public readonly string $environment,
        public readonly int $configVersion,
        public readonly array $secret,
        public readonly array $metadata,
    ) {}

    public function metadataValue(string $key, mixed $default = null): mixed
    {
        return $this->metadata[$key] ?? $default;
    }

    public function secretValue(string $key, mixed $default = null): mixed
    {
        return $this->secret[$key] ?? $default;
    }
}
