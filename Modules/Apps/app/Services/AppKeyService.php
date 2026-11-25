<?php

namespace Modules\Apps\app\Services;

use App\Enums\AppKeyType;
use App\Realtime\RealtimeCredentialReference;
use App\Realtime\RealtimeSubscriptionManager;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Exceptions\AppKeyStateException;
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
            ->orderBy('id')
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
        $key = $this->issue($app, $type, $data);

        return ['key' => $key, 'raw_key' => (string) $key->rawKey];
    }

    /**
     * Revoke an app key (soft-revoke).
     *
     * @throws AppKeyStateException for the application id, which is not a credential
     */
    public function revoke(AppKey $key): bool
    {
        if ($key->isIdentifier()) {
            throw AppKeyStateException::identifier();
        }

        $revoked = DB::transaction(function () use ($key): bool {
            $locked = AppKey::query()->whereKey($key->id)->lockForUpdate()->first();

            if ($locked === null || $locked->is_revoked) {
                return false;
            }

            return $locked->revoke();
        });

        if ($revoked) {
            $key->refresh();
            $this->dropRealtimeSubscriptions($key);
        }

        return $revoked;
    }

    /**
     * Rotate a key: revoke it and issue a replacement of the same type, name, scopes and
     * expiry, atomically.
     *
     * The old row is locked for the whole operation. If the replacement cannot be
     * created, the transaction rolls back and the old key stays valid. A second rotation
     * of the same key waits for the first, then finds it revoked and is refused, so two
     * concurrent rotations never leave two replacements.
     *
     * @return array{key: AppKey, raw_key: string}
     *
     * @throws AppKeyStateException when the key is the application id or already revoked
     */
    public function regenerate(AppKey $key): array
    {
        if ($key->isIdentifier()) {
            throw AppKeyStateException::identifier();
        }

        $replacement = DB::transaction(function () use ($key): AppKey {
            $locked = AppKey::query()->whereKey($key->id)->lockForUpdate()->first();

            if ($locked === null || $locked->is_revoked) {
                throw AppKeyStateException::alreadyRevoked();
            }

            $locked->revoke();

            return $this->issue($locked->app, $locked->key_type, [
                'name' => $locked->name,
                'scopes' => $locked->scopes,
                'expires_at' => $locked->expires_at?->toDateTimeString(),
            ]);
        });

        $key->refresh();
        $this->dropRealtimeSubscriptions($key);

        return ['key' => $replacement, 'raw_key' => (string) $replacement->rawKey];
    }

    /**
     * Issue a key whose raw value is available once, on $rawKey.
     *
     * @param  array{name?: string|null, scopes?: array<string>|null, expires_at?: string|null}  $data
     */
    protected function issue(App $app, AppKeyType $type, array $data = []): AppKey
    {
        return AppKey::issue($app, $type, $data);
    }

    /**
     * Realtime subscriptions authorised by a key end when the key does. Runs after the
     * revoking transaction has committed.
     */
    protected function dropRealtimeSubscriptions(AppKey $key): void
    {
        $this->subscriptionManager->removeByCredential(
            new RealtimeCredentialReference(RealtimeCredentialReference::APP_KEY, $key->id),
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
