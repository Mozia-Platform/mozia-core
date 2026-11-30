<?php

namespace App\Models;

use App\Casts\EncryptedPluginConfig;
use App\Services\Push\PushProviderCredentials;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Apps\app\Models\App;

/**
 * Per-app push provider configuration (Push-02).
 *
 * `credentials` is encrypted at rest and **write-only**: it is in `$hidden`, so it is never
 * array/JSON-serialised into an API/Dashboard response, log line, or event payload. Safe,
 * non-secret configuration is exposed through {@see self::safeMetadata()} only.
 *
 * @property int $app_id
 * @property string $provider
 * @property string $environment
 * @property bool $enabled
 * @property int $version
 * @property array<string, mixed> $credentials
 * @property array<string, mixed>|null $metadata
 */
class PushProviderConfig extends Model
{
    protected $hidden = [
        'credentials',
    ];

    protected $fillable = [
        'app_id',
        'provider',
        'environment',
        'enabled',
        'version',
        'credentials',
        'metadata',
        'validated_at',
    ];

    protected function casts(): array
    {
        return [
            'credentials' => EncryptedPluginConfig::class,
            'metadata' => 'array',
            'enabled' => 'boolean',
            'validated_at' => 'datetime',
        ];
    }

    public function app(): BelongsTo
    {
        return $this->belongsTo(App::class);
    }

    /**
     * Build the execution-time credentials DTO from the decrypted secret + metadata. Called only
     * inside the worker/resolver, never serialised.
     */
    public function toCredentials(): PushProviderCredentials
    {
        return new PushProviderCredentials(
            provider: $this->provider,
            environment: $this->environment,
            configVersion: (int) $this->version,
            secret: is_array($this->credentials) ? $this->credentials : [],
            metadata: is_array($this->metadata) ? $this->metadata : [],
        );
    }

    /**
     * Non-secret configuration safe to return to an authorized manager: presence of credentials
     * plus the public metadata. Never includes private key material.
     *
     * @return array<string, mixed>
     */
    public function safeMetadata(): array
    {
        $meta = is_array($this->metadata) ? $this->metadata : [];

        return [
            'id' => $this->id,
            'provider' => $this->provider,
            'environment' => $this->environment,
            'enabled' => (bool) $this->enabled,
            'version' => (int) $this->version,
            'configured' => $this->credentials !== [] && $this->credentials !== null,
            'metadata' => $meta, // project_id / team_id / key_id / bundle_id — non-secret
            'validated_at' => optional($this->validated_at)?->toIso8601String(),
        ];
    }
}
