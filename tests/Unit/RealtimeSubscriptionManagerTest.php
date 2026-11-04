<?php

use App\Realtime\RealtimeCredentialReference;
use App\Realtime\RealtimeSubscription;
use App\Realtime\RealtimeSubscriptionManager;
use App\Support\Query\QueryDTO;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    // Switch to the array store FIRST. Flushing beforehand ran against the default
    // store, which is redis in CI, and RedisStore::flush() is FLUSHDB — it ignores the
    // key prefix and wipes the whole database. Tests\TestCase already gives each test
    // its own cache namespace, so a fresh array store is all the isolation this needs.
    config()->set('cache.default', 'array');
    Cache::store('array')->flush();
});

afterEach(function (): void {
    Cache::store('array')->flush();
});

function makeRealtimeSubscription(
    string $id,
    string $connectionId,
    int $collectionId = 10,
): RealtimeSubscription {
    return new RealtimeSubscription(
        id: $id,
        appId: 1,
        collectionId: $collectionId,
        connectionId: $connectionId,
        channelToken: 'channel-'.str_replace('sub-', '', $id).'-12345678901234567890123456789012',
        queryDto: new QueryDTO,
        credential: new RealtimeCredentialReference('app_key', 1),
        createdAt: now()->toISOString(),
    );
}

it('counts subscriptions per connection and unique connections per app', function (): void {
    $manager = app(RealtimeSubscriptionManager::class);

    $manager->subscribe(makeRealtimeSubscription('sub-1', 'conn-a', 10));
    $manager->subscribe(makeRealtimeSubscription('sub-2', 'conn-a', 11));
    $manager->subscribe(makeRealtimeSubscription('sub-3', 'conn-b', 10));

    expect($manager->countForConnection('conn-a'))->toBe(2)
        ->and($manager->countForConnection('conn-b'))->toBe(1)
        ->and($manager->countForApp(1))->toBe(2);
});

it('refreshes active connections and returns false after disconnect cleanup', function (): void {
    $manager = app(RealtimeSubscriptionManager::class);

    $manager->subscribe(makeRealtimeSubscription('sub-1', 'conn-a'));

    expect($manager->refreshConnectionTtl('conn-a'))->toBeTrue();

    $manager->removeByConnection('conn-a');

    expect($manager->countForConnection('conn-a'))->toBe(0)
        ->and($manager->countForApp(1))->toBe(0)
        ->and($manager->refreshConnectionTtl('conn-a'))->toBeFalse();
});

it('prunes stale collection subscriptions when the owning connection disappears', function (): void {
    $manager = app(RealtimeSubscriptionManager::class);

    $manager->subscribe(makeRealtimeSubscription('sub-1', 'conn-a'));

    Cache::forget('mozia:realtime:conn:conn-a');

    expect($manager->findForCollection(1, 10))->toHaveCount(0)
        ->and($manager->countForApp(1))->toBe(0);
});

it('rejects a private channel after its owning connection expires', function (): void {
    $manager = app(RealtimeSubscriptionManager::class);
    $subscription = makeRealtimeSubscription('sub-1', 'conn-a');

    $manager->subscribe($subscription);

    Cache::forget('mozia:realtime:conn:conn-a');

    expect($manager->findByPrivateChannel($subscription->privateChannelName()))->toBeNull()
        ->and(Cache::has('mozia:realtime:channel:'.$subscription->channelToken))->toBeFalse()
        ->and($manager->findForCollection(1, 10))->toHaveCount(0);
});

it('prunes stale connection indexes when the collection state disappears', function (): void {
    $manager = app(RealtimeSubscriptionManager::class);

    $manager->subscribe(makeRealtimeSubscription('sub-1', 'conn-a'));

    Cache::forget('mozia:realtime:app:1:collection:10');

    expect($manager->countForConnection('conn-a'))->toBe(0)
        ->and($manager->refreshConnectionTtl('conn-a'))->toBeFalse();
});

it('refreshes active connections while pruning only stale subscriptions', function (): void {
    $manager = app(RealtimeSubscriptionManager::class);

    $manager->subscribe(makeRealtimeSubscription('sub-1', 'conn-a'));
    $manager->subscribe(makeRealtimeSubscription('sub-2', 'conn-a', 11));

    Cache::forget('mozia:realtime:app:1:collection:10');

    expect($manager->refreshConnectionTtl('conn-a'))->toBeTrue()
        ->and($manager->countForConnection('conn-a'))->toBe(1)
        ->and($manager->countForApp(1))->toBe(1)
        ->and($manager->findForCollection(1, 11))->toHaveCount(1);
});
