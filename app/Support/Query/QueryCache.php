<?php

namespace App\Support\Query;

use Illuminate\Support\Facades\Cache;
use Modules\Collections\app\Models\Collection;

/**
 * Transparent cache layer for record queries.
 *
 * Cache keys are scoped by app + collection + a hash of the full query.
 * Invalidation is tag-based: every write to a collection's records
 * flushes all cached queries for that collection.
 *
 * Falls back gracefully when the cache driver doesn't support tags
 * (e.g. the `file` or `array` driver in tests).
 */
class QueryCache
{
    protected const TTL_SECONDS = 60;

    /**
     * Attempt to serve a cached result, or execute the callback and cache it.
     *
     * @param  callable(): array{items: \Illuminate\Database\Eloquent\Collection, total: int}  $callback
     * @return array{items: \Illuminate\Database\Eloquent\Collection, total: int}
     */
    public function remember(Collection $collection, QueryDTO $query, callable $callback, ?RecordReadScope $scope = null): array
    {
        // REL-03: a scoped result depends on record ACLs and role memberships, and not every
        // write to those fires the events that flush this cache, so a cached answer could
        // outlive a revoked grant. Only a scope that reads every record is cached.
        if (! $this->isTaggable() || ($scope !== null && ! $scope->isCacheable())) {
            return $callback();
        }

        $key = $this->cacheKey($collection, $query, $scope);
        $tags = $this->tags($collection);

        return Cache::tags($tags)->remember($key, self::TTL_SECONDS, $callback);
    }

    /**
     * Invalidate all cached queries for a collection.
     */
    public function invalidateCollection(int $appId, int $collectionId): void
    {
        if (! $this->isTaggable()) {
            return;
        }

        try {
            Cache::tags([$this->collectionTag($appId, $collectionId)])->flush();
        } catch (\Throwable) {
            // Silently ignore if tags aren't supported at runtime
        }
    }

    /**
     * Invalidate all cached queries for an entire app.
     */
    public function invalidateApp(int $appId): void
    {
        if (! $this->isTaggable()) {
            return;
        }

        try {
            Cache::tags(["records:app:{$appId}"])->flush();
        } catch (\Throwable) {
        }
    }

    protected function cacheKey(Collection $collection, QueryDTO $query, ?RecordReadScope $scope = null): string
    {
        $hash = md5(serialize([
            $scope?->fingerprint() ?? 'unscoped',
            $query->conditions,
            $query->orders,
            $query->limit,
            $query->skip,
            $query->cursor,
            $query->cursorDirection,
            $query->includeTotal,
        ]));

        return "records:{$collection->app_id}:{$collection->id}:{$hash}";
    }

    /**
     * @return array<string>
     */
    protected function tags(Collection $collection): array
    {
        return [
            "records:app:{$collection->app_id}",
            $this->collectionTag($collection->app_id, $collection->id),
        ];
    }

    protected function collectionTag(int $appId, int $collectionId): string
    {
        return "records:app:{$appId}:col:{$collectionId}";
    }

    protected function isTaggable(): bool
    {
        $store = Cache::getStore();

        return $store instanceof \Illuminate\Cache\TaggableStore;
    }
}
