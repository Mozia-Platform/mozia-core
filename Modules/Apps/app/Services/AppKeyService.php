<?php

namespace Modules\Apps\app\Services;

use App\Enums\AppKeyType;
use App\Realtime\RealtimeCredentialReference;
use App\Realtime\RealtimeSubscriptionManager;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;

class AppKeyService
{
    public function __construct(
        protected RealtimeSubscriptionManager $subscriptionManager,
    ) {}

    /**
     * List all keys for an app (active only by default).
     *
     * @return array{items: \Illuminate\Database\Eloquent\Collection, total: int}
     */
    public function listForApp(App $app, int $limit = 50, int $skip = 0, bool $includeRevoked = false): array
    {
        $query = AppKey::query()
            ->where('app_id', $app->id);

        if (! $includeRevoked) {
            $query->where('is_revoked', false);
        }

        $total = $query->count();

        $items = (clone $query)
            ->orderByRaw("CASE key_type
                WHEN 'application_id' THEN 1
                WHEN 'client_key' THEN 2
                WHEN 'javascript_key' THEN 3
                WHEN 'dotnet_key' THEN 4
                WHEN 'rest_api_key' THEN 5
                WHEN 'webhook_key' THEN 6
                WHEN 'file_key' THEN 7
                WHEN 'master_key' THEN 8
                WHEN 'admin' THEN 9
                WHEN 'write' THEN 10
                WHEN 'read' THEN 11
                ELSE 12
            END")
            ->skip($skip)
            ->take($limit)
            ->get();

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Generate a new key of the given type for an app.
     *
     * Returns the raw key value along with the created model -- this is the only
     * time the raw key is available.
     *
     * @param  array{name?: string, scopes?: array<string>, expires_at?: string}  $data
     * @return array{key: AppKey, raw_key: string}
     */
    public function generate(App $app, AppKeyType $type, array $data = []): array
    {
        $rawKey = AppKey::generateKeyValue($type);

        $key = AppKey::query()->create([
            'app_id' => $app->id,
            'name' => $data['name'] ?? $type->label(),
            'key_type' => $type,
            'key_value' => $rawKey,
            'key_hash' => AppKey::hashKeyValue($rawKey),
            'scopes' => $data['scopes'] ?? null,
            'expires_at' => $data['expires_at'] ?? null,
        ]);

        return ['key' => $key, 'raw_key' => $rawKey];
    }

    /**
     * Revoke an app key (soft-revoke).
     */
    public function revoke(AppKey $key): bool
    {
        $revoked = $key->revoke();

        if ($revoked) {
            $this->subscriptionManager->removeByCredential(
                new RealtimeCredentialReference(RealtimeCredentialReference::APP_KEY, $key->id),
            );
        }

        return $revoked;
    }

    /**
     * Regenerate a key (revoke old, create new of same type).
     *
     * @return array{key: AppKey, raw_key: string}
     */
    public function regenerate(AppKey $key): array
    {
        $this->revoke($key);

        return $this->generate(
            $key->app,
            $key->key_type,
            [
                'name' => $key->name,
                'scopes' => $key->scopes,
                'expires_at' => $key->expires_at?->toDateTimeString(),
            ],
        );
    }

    /**
     * Find a key by ID for a given app.
     */
    public function findForApp(App $app, int $keyId): ?AppKey
    {
        return AppKey::query()
            ->where('app_id', $app->id)
            ->where('id', $keyId)
            ->first();
    }

    /**
     * Validate a raw key value and return the matching active key.
     */
    public function validateKey(string $rawKeyValue): ?AppKey
    {
        $keyHash = AppKey::hashKeyValue($rawKeyValue);

        $key = AppKey::query()
            ->where('key_hash', $keyHash)
            ->where('is_revoked', false)
            ->with('app.owner')
            ->first();

        // Fallback for pre-migration keys
        if (! $key) {
            $key = AppKey::query()
                ->where('key_value', $rawKeyValue)
                ->where('is_revoked', false)
                ->whereNull('key_hash')
                ->with('app.owner')
                ->first();
        }

        if (! $key || $key->isExpired()) {
            return null;
        }

        return $key;
    }
}
