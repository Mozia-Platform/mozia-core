<?php

namespace App\Realtime;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Manages realtime subscriptions using Redis (or the configured cache driver).
 *
 * Key format: mozia:realtime:app:{app_id}:collection:{collection_id}
 * Connection index: mozia:realtime:conn:{connectionId} (TTL 120s — self-healing on crash/network drop)
 */
class RealtimeSubscriptionManager
{
    protected const KEY_PREFIX = 'mozia:realtime';

    /** Subscription state should expire alongside the owning connection unless refreshed. */
    protected const TTL_SECONDS = 120;

    /** Connection keys expire after 120s if no heartbeat — prevents ghost subscriptions. */
    protected const CONNECTION_TTL_SECONDS = 120;

    /** Log warning when a single collection exceeds this subscription count. */
    protected const SUBSCRIPTION_CAP_WARNING = 10000;

    /**
     * @var array<string, true>
     */
    protected array $pruningCollections = [];

    public function subscribe(RealtimeSubscription $subscription): string
    {
        $key = $this->collectionKey($subscription->appId, $subscription->collectionId);

        $subscriptions = $this->getAll($key);
        $subscriptions[$subscription->id] = $subscription->toArray();

        Cache::put($key, $subscriptions, self::TTL_SECONDS);

        $this->addToConnectionIndex($subscription->connectionId, $subscription->id, $subscription->appId, $subscription->collectionId);
        Cache::put($this->channelKey($subscription->channelToken), [
            'app_id' => $subscription->appId,
            'collection_id' => $subscription->collectionId,
            'subscription_id' => $subscription->id,
        ], self::TTL_SECONDS);
        $this->addToCredentialIndex($subscription);
        $this->rememberCollectionForApp($subscription->appId, $subscription->collectionId);

        return $subscription->id;
    }

    public function unsubscribe(
        int $appId,
        int $collectionId,
        string $subscriptionId,
        ?RealtimeCredentialReference $credential = null,
    ): bool {
        $key = $this->collectionKey($appId, $collectionId);
        $subscriptions = $this->getAll($key);

        if (! isset($subscriptions[$subscriptionId])) {
            return false;
        }

        $subscription = RealtimeSubscription::fromArray($subscriptions[$subscriptionId]);
        if ($credential !== null && ! $subscription->credential->equals($credential)) {
            return false;
        }

        $connectionId = $subscription->connectionId;
        $this->removeFromCollection($appId, $collectionId, $subscriptionId);

        if ($connectionId) {
            $this->removeFromConnectionIndex($connectionId, $subscriptionId);
        }

        return true;
    }

    public function removeByConnection(string $connectionId, ?RealtimeCredentialReference $credential = null): void
    {
        $connKey = $this->connectionKey($connectionId);
        $index = Cache::get($connKey, []);

        if (empty($index)) {
            return;
        }

        foreach ($index as $subscriptionId => $meta) {
            $appId = (int) ($meta['app_id'] ?? 0);
            $collectionId = (int) ($meta['collection_id'] ?? 0);
            if ($appId > 0 && $collectionId > 0 && $this->subscriptionMatchesCredential($appId, $collectionId, $subscriptionId, $credential)) {
                $this->removeFromCollection($appId, $collectionId, $subscriptionId);
            }
        }

        if ($credential === null) {
            Cache::forget($connKey);
        } else {
            $this->pruneConnectionIndex($connectionId, Cache::get($connKey, []));
        }
    }

    protected function removeFromCollection(int $appId, int $collectionId, string $subscriptionId): void
    {
        $key = $this->collectionKey($appId, $collectionId);
        $subscriptions = $this->getAll($key);

        if (isset($subscriptions[$subscriptionId])) {
            $subscription = RealtimeSubscription::fromArray($subscriptions[$subscriptionId]);
            Cache::forget($this->channelKey($subscription->channelToken));
            $this->removeFromCredentialIndex($subscription);
            $this->removeFromConnectionIndex($subscription->connectionId, $subscriptionId);
            unset($subscriptions[$subscriptionId]);
        }

        if (empty($subscriptions)) {
            Cache::forget($key);
            $this->forgetCollectionForApp($appId, $collectionId);
        } else {
            Cache::put($key, $subscriptions, self::TTL_SECONDS);
        }
    }

    /**
     * @return array<RealtimeSubscription>
     */
    public function findForCollection(int $appId, int $collectionId): array
    {
        $key = $this->collectionKey($appId, $collectionId);
        $raw = $this->pruneInactiveSubscriptions($appId, $collectionId, $this->getAll($key));

        if (count($raw) > self::SUBSCRIPTION_CAP_WARNING) {
            Log::warning('Realtime subscription cap exceeded', [
                'app_id' => $appId,
                'collection_id' => $collectionId,
                'count' => count($raw),
                'cap' => self::SUBSCRIPTION_CAP_WARNING,
            ]);
        }

        $subscriptions = [];
        foreach ($raw as $data) {
            $subscriptions[] = RealtimeSubscription::fromArray($data);
        }

        return $subscriptions;
    }

    public static function generateId(): string
    {
        return 'sub_'.Str::random(24);
    }

    public static function generateChannelToken(): string
    {
        return Str::random(48);
    }

    public function findByPrivateChannel(string $channelName): ?RealtimeSubscription
    {
        if (! preg_match('/^private-realtime\.([A-Za-z0-9_-]{32,80})$/', $channelName, $matches)) {
            return null;
        }

        $location = Cache::get($this->channelKey($matches[1]));
        if (! is_array($location)) {
            return null;
        }

        $appId = (int) ($location['app_id'] ?? 0);
        $collectionId = (int) ($location['collection_id'] ?? 0);
        $subscriptionId = $location['subscription_id'] ?? null;
        if ($appId <= 0 || $collectionId <= 0 || ! is_string($subscriptionId)) {
            return null;
        }

        $subscription = null;
        foreach ($this->findForCollection($appId, $collectionId) as $candidate) {
            if ($candidate->id === $subscriptionId) {
                $subscription = $candidate;

                break;
            }
        }

        if ($subscription === null) {
            Cache::forget($this->channelKey($matches[1]));

            return null;
        }

        return hash_equals($subscription->privateChannelName(), $channelName) ? $subscription : null;
    }

    public function remove(RealtimeSubscription $subscription): void
    {
        $this->removeFromCollection($subscription->appId, $subscription->collectionId, $subscription->id);
    }

    public function removeByCredential(RealtimeCredentialReference $credential): void
    {
        $index = Cache::get($this->credentialKey($credential), []);
        foreach ($index as $meta) {
            $appId = (int) ($meta['app_id'] ?? 0);
            $collectionId = (int) ($meta['collection_id'] ?? 0);
            $subscriptionId = $meta['subscription_id'] ?? null;
            if ($appId > 0 && $collectionId > 0 && is_string($subscriptionId)) {
                $this->removeFromCollection($appId, $collectionId, $subscriptionId);
            }
        }

        Cache::forget($this->credentialKey($credential));
    }

    public function connectionBelongsTo(string $connectionId, RealtimeCredentialReference $credential): bool
    {
        $index = $this->pruneConnectionIndex($connectionId, Cache::get($this->connectionKey($connectionId), []));
        if ($index === []) {
            return true;
        }

        foreach ($index as $subscriptionId => $meta) {
            if (! $this->subscriptionMatchesCredential((int) $meta['app_id'], (int) $meta['collection_id'], $subscriptionId, $credential)) {
                return false;
            }
        }

        return true;
    }

    protected function collectionKey(int $appId, int $collectionId): string
    {
        return self::KEY_PREFIX.":app:{$appId}:collection:{$collectionId}";
    }

    protected function appCollectionsKey(int $appId): string
    {
        return self::KEY_PREFIX.":app:{$appId}:collections";
    }

    protected function connectionKey(string $connectionId): string
    {
        return self::KEY_PREFIX.':conn:'.$connectionId;
    }

    protected function channelKey(string $channelToken): string
    {
        return self::KEY_PREFIX.':channel:'.$channelToken;
    }

    protected function credentialKey(RealtimeCredentialReference $credential): string
    {
        return self::KEY_PREFIX.':credential:'.$credential->cacheKey();
    }

    protected function addToConnectionIndex(string $connectionId, string $subscriptionId, int $appId, int $collectionId): void
    {
        $connKey = $this->connectionKey($connectionId);
        $index = Cache::get($connKey, []);
        $index[$subscriptionId] = ['app_id' => $appId, 'collection_id' => $collectionId];
        Cache::put($connKey, $index, self::CONNECTION_TTL_SECONDS);
    }

    protected function removeFromConnectionIndex(string $connectionId, string $subscriptionId): void
    {
        $connKey = $this->connectionKey($connectionId);
        $index = Cache::get($connKey, []);

        unset($index[$subscriptionId]);

        if (empty($index)) {
            Cache::forget($connKey);
        } else {
            Cache::put($connKey, $index, self::CONNECTION_TTL_SECONDS);
        }
    }

    /**
     * Count active subscriptions for a connection (for rate limiting).
     */
    public function countForConnection(string $connectionId): int
    {
        $connKey = $this->connectionKey($connectionId);
        $index = $this->pruneConnectionIndex($connectionId, Cache::get($connKey, []));

        return count($index);
    }

    /**
     * Count active subscriptions for an app (for quota checks).
     */
    public function countForApp(int $appId): int
    {
        $collectionIds = Cache::get($this->appCollectionsKey($appId), []);
        $connections = [];

        foreach ($collectionIds as $collectionId) {
            foreach ($this->findForCollection($appId, (int) $collectionId) as $subscription) {
                $connections[$subscription->connectionId] = true;
            }
        }

        return count($connections);
    }

    /**
     * Refresh connection TTL (call on heartbeat). Keeps connection alive; expires if client crashes.
     */
    public function refreshConnectionTtl(string $connectionId, ?RealtimeCredentialReference $credential = null): bool
    {
        $connKey = $this->connectionKey($connectionId);
        $index = $this->pruneConnectionIndex($connectionId, Cache::get($connKey, []));

        if (empty($index)) {
            return false;
        }

        if ($credential !== null && ! $this->connectionBelongsTo($connectionId, $credential)) {
            return false;
        }

        Cache::put($connKey, $index, self::CONNECTION_TTL_SECONDS);

        $appIds = [];
        foreach ($index as $subscriptionId => $meta) {
            $appId = (int) ($meta['app_id'] ?? 0);
            $collectionId = (int) ($meta['collection_id'] ?? 0);

            if ($appId <= 0 || $collectionId <= 0) {
                continue;
            }

            $appIds[$appId] = true;

            $collectionKey = $this->collectionKey($appId, $collectionId);
            $subscriptions = $this->pruneInactiveSubscriptions($appId, $collectionId, $this->getAll($collectionKey));
            if (! empty($subscriptions)) {
                Cache::put($collectionKey, $subscriptions, self::TTL_SECONDS);

                if (isset($subscriptions[$subscriptionId])) {
                    $subscription = RealtimeSubscription::fromArray($subscriptions[$subscriptionId]);
                    Cache::put($this->channelKey($subscription->channelToken), [
                        'app_id' => $subscription->appId,
                        'collection_id' => $subscription->collectionId,
                        'subscription_id' => $subscription->id,
                    ], self::TTL_SECONDS);
                    $this->addToCredentialIndex($subscription);
                }
            } else {
                Cache::forget($collectionKey);
                $this->forgetCollectionForApp($appId, $collectionId);
            }
        }

        foreach (array_keys($appIds) as $appId) {
            $collectionsKey = $this->appCollectionsKey((int) $appId);
            $collections = Cache::get($collectionsKey, []);

            if (! empty($collections)) {
                Cache::put($collectionsKey, $collections, self::TTL_SECONDS);
            }
        }

        return true;
    }

    protected function addToCredentialIndex(RealtimeSubscription $subscription): void
    {
        $key = $this->credentialKey($subscription->credential);
        $index = Cache::get($key, []);
        $index[$subscription->id] = [
            'app_id' => $subscription->appId,
            'collection_id' => $subscription->collectionId,
            'subscription_id' => $subscription->id,
        ];
        Cache::put($key, $index, self::TTL_SECONDS);
    }

    protected function removeFromCredentialIndex(RealtimeSubscription $subscription): void
    {
        $key = $this->credentialKey($subscription->credential);
        $index = Cache::get($key, []);
        unset($index[$subscription->id]);

        if ($index === []) {
            Cache::forget($key);
        } else {
            Cache::put($key, $index, self::TTL_SECONDS);
        }
    }

    protected function subscriptionMatchesCredential(
        int $appId,
        int $collectionId,
        string $subscriptionId,
        ?RealtimeCredentialReference $credential,
    ): bool {
        if ($credential === null) {
            return true;
        }

        $subscriptions = $this->getAll($this->collectionKey($appId, $collectionId));
        if (! isset($subscriptions[$subscriptionId])) {
            return false;
        }

        return RealtimeSubscription::fromArray($subscriptions[$subscriptionId])->credential->equals($credential);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    protected function getAll(string $key): array
    {
        return Cache::get($key, []);
    }

    /**
     * @param  array<string, array<string, mixed>>  $subscriptions
     * @return array<string, array<string, mixed>>
     */
    protected function pruneInactiveSubscriptions(int $appId, int $collectionId, array $subscriptions): array
    {
        $collectionPruneKey = "{$appId}:{$collectionId}";
        if (isset($this->pruningCollections[$collectionPruneKey])) {
            return $subscriptions;
        }

        $this->pruningCollections[$collectionPruneKey] = true;

        foreach ($subscriptions as $subscriptionId => $data) {
            $connectionId = $data['connection_id'] ?? null;

            if (! is_string($connectionId) || $connectionId === '') {
                $this->removeFromCollection($appId, $collectionId, $subscriptionId);
                unset($subscriptions[$subscriptionId]);

                continue;
            }

            $index = $this->pruneConnectionIndex($connectionId, Cache::get($this->connectionKey($connectionId), []));
            if (! isset($index[$subscriptionId])) {
                $this->removeFromCollection($appId, $collectionId, $subscriptionId);
                unset($subscriptions[$subscriptionId]);
            }
        }

        unset($this->pruningCollections[$collectionPruneKey]);

        return $subscriptions;
    }

    /**
     * @param  array<string, array{app_id?: int, collection_id?: int}>  $index
     * @return array<string, array{app_id?: int, collection_id?: int}>
     */
    protected function pruneConnectionIndex(string $connectionId, array $index): array
    {
        if (empty($index)) {
            Cache::forget($this->connectionKey($connectionId));

            return [];
        }

        $activeIndex = [];

        foreach ($index as $subscriptionId => $meta) {
            $appId = (int) ($meta['app_id'] ?? 0);
            $collectionId = (int) ($meta['collection_id'] ?? 0);

            if ($appId <= 0 || $collectionId <= 0) {
                continue;
            }

            $subscriptions = $this->getAll($this->collectionKey($appId, $collectionId));
            if (! isset($subscriptions[$subscriptionId])) {
                continue;
            }

            $activeIndex[$subscriptionId] = $meta;
        }

        $connKey = $this->connectionKey($connectionId);

        if (empty($activeIndex)) {
            Cache::forget($connKey);

            return [];
        }

        if ($activeIndex !== $index) {
            Cache::put($connKey, $activeIndex, self::CONNECTION_TTL_SECONDS);
        }

        return $activeIndex;
    }

    protected function rememberCollectionForApp(int $appId, int $collectionId): void
    {
        $key = $this->appCollectionsKey($appId);
        $collectionIds = Cache::get($key, []);
        $collectionIds[(string) $collectionId] = $collectionId;

        Cache::put($key, $collectionIds, self::TTL_SECONDS);
    }

    protected function forgetCollectionForApp(int $appId, int $collectionId): void
    {
        $key = $this->appCollectionsKey($appId);
        $collectionIds = Cache::get($key, []);

        unset($collectionIds[(string) $collectionId]);

        if (empty($collectionIds)) {
            Cache::forget($key);
        } else {
            Cache::put($key, $collectionIds, self::TTL_SECONDS);
        }
    }
}
