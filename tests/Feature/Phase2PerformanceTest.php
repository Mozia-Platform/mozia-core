<?php

use App\Events\RecordCreated;
use App\Jobs\BroadcastRealtimeEventJob;
use App\Listeners\CreateCollectionPartition;
use App\Listeners\RecordVersionHistory;
use App\Realtime\RealtimeEventBroadcaster;
use App\Realtime\RealtimeSubscriptionManager;
use Illuminate\Support\Facades\Queue;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/*
|--------------------------------------------------------------------------
| Phase 2 — Performance & Scalability
|--------------------------------------------------------------------------
|
| Tests for: queued broadcasting, removeByConnection, queued listeners,
| cloud code timeout fallback.
|
*/

// ═══════════════════════════════════════════════════════════
// Queued Realtime Broadcasting
// ═══════════════════════════════════════════════════════════

test('RealtimeEventBroadcaster dispatches BroadcastRealtimeEventJob', function () {
    Queue::fake();
    // REL-06: the job is only queued where a transport can deliver it (the test env
    // defaults to the `null` broadcaster); without one nothing is queued, see
    // UnsupportedFeatureSafetyTest.
    config()->set('broadcasting.default', 'reverb');
    config()->set('broadcasting.connections.reverb.key', 'test-key');
    config()->set('broadcasting.connections.reverb.secret', 'test-secret');
    config()->set('broadcasting.connections.reverb.app_id', 'test-app-id');

    $user = \App\Models\User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create(['app_id' => $app->id]);
    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
    ]);

    $broadcaster = app(RealtimeEventBroadcaster::class);
    $broadcaster->handle(new RecordCreated($app, $record));

    Queue::assertPushed(BroadcastRealtimeEventJob::class, function (BroadcastRealtimeEventJob $job) use ($app, $record) {
        return $job->appId === $app->id
            && $job->collectionId === $record->collection_id
            && $job->eventType === 'record.created'
            && $job->recordSnapshot['id'] === $record->id;
    });
});

test('BroadcastRealtimeEventJob has correct retry and backoff', function () {
    $job = new BroadcastRealtimeEventJob(1, 1, 'record.created', [
        'id' => 1,
        'collection_id' => 1,
        'data' => [],
        'acl' => [],
        'created_at' => now()->toISOString(),
        'updated_at' => now()->toISOString(),
    ]);

    expect($job->tries)->toBe(3)
        ->and($job->backoff)->toBe([5, 10, 15]);
});

// ═══════════════════════════════════════════════════════════
// Connection Cleanup (removeByConnection)
// ═══════════════════════════════════════════════════════════

test('refreshConnectionTtl keeps connection alive', function () {
    $manager = app(RealtimeSubscriptionManager::class);
    $dto = new \App\Support\Query\QueryDTO;

    $connId = 'conn_ttl_test_'.uniqid();
    $sub = new \App\Realtime\RealtimeSubscription(
        id: 'sub_ttl',
        appId: 1,
        collectionId: 10,
        connectionId: $connId,
        channelToken: 'phase2-ttl-channel-123456789012345678901234',
        queryDto: $dto,
        credential: new \App\Realtime\RealtimeCredentialReference('dashboard_user', 1),
        createdAt: now()->toISOString(),
    );
    $manager->subscribe($sub);

    expect($manager->refreshConnectionTtl($connId))->toBeTrue();
    expect($manager->refreshConnectionTtl('nonexistent_conn'))->toBeFalse();
});

test('countForConnection returns subscription count per connection', function () {
    $manager = app(RealtimeSubscriptionManager::class);
    $dto = new \App\Support\Query\QueryDTO;

    $connId = 'conn_count_test_'.uniqid();
    expect($manager->countForConnection($connId))->toBe(0);

    $sub1 = new \App\Realtime\RealtimeSubscription(
        id: 'sub_count_1',
        appId: 1,
        collectionId: 10,
        connectionId: $connId,
        channelToken: 'phase2-count-channel-1-12345678901234567890',
        queryDto: $dto,
        credential: new \App\Realtime\RealtimeCredentialReference('dashboard_user', 1),
        createdAt: now()->toISOString(),
    );
    $manager->subscribe($sub1);
    expect($manager->countForConnection($connId))->toBe(1);

    $sub2 = new \App\Realtime\RealtimeSubscription(
        id: 'sub_count_2',
        appId: 1,
        collectionId: 10,
        connectionId: $connId,
        channelToken: 'phase2-count-channel-2-12345678901234567890',
        queryDto: $dto,
        credential: new \App\Realtime\RealtimeCredentialReference('dashboard_user', 1),
        createdAt: now()->toISOString(),
    );
    $manager->subscribe($sub2);
    expect($manager->countForConnection($connId))->toBe(2);

    $manager->removeByConnection($connId);
    expect($manager->countForConnection($connId))->toBe(0);
});

test('countForApp returns subscription count per app', function () {
    $manager = app(RealtimeSubscriptionManager::class);
    $dto = new \App\Support\Query\QueryDTO;

    $connId = 'conn_appcount_'.uniqid();
    expect($manager->countForApp(99))->toBe(0);

    $sub = new \App\Realtime\RealtimeSubscription(
        id: 'sub_app_1',
        appId: 99,
        collectionId: 10,
        connectionId: $connId,
        channelToken: 'phase2-app-channel-123456789012345678901234',
        queryDto: $dto,
        credential: new \App\Realtime\RealtimeCredentialReference('dashboard_user', 1),
        createdAt: now()->toISOString(),
    );
    $manager->subscribe($sub);
    expect($manager->countForApp(99))->toBe(1);

    $manager->removeByConnection($connId);
    expect($manager->countForApp(99))->toBe(0);
});

test('countForConnection self-heals when a collection key expires before the connection key', function () {
    $manager = app(RealtimeSubscriptionManager::class);
    $dto = new \App\Support\Query\QueryDTO;

    $connId = 'conn_self_heal_'.uniqid();
    $sub = new \App\Realtime\RealtimeSubscription(
        id: 'sub_self_heal',
        appId: 1,
        collectionId: 10,
        connectionId: $connId,
        channelToken: 'phase2-heal-channel-12345678901234567890123',
        queryDto: $dto,
        credential: new \App\Realtime\RealtimeCredentialReference('dashboard_user', 1),
        createdAt: now()->toISOString(),
    );

    $manager->subscribe($sub);
    expect($manager->countForConnection($connId))->toBe(1);

    \Illuminate\Support\Facades\Cache::forget('mozia:realtime:app:1:collection:10');

    expect($manager->countForConnection($connId))->toBe(0)
        ->and($manager->refreshConnectionTtl($connId))->toBeFalse();
});

test('removeByConnection removes all subscriptions for connection', function () {
    $manager = app(RealtimeSubscriptionManager::class);
    $dto = new \App\Support\Query\QueryDTO;

    $connId = 'conn_load_test_'.uniqid();
    $sub1 = new \App\Realtime\RealtimeSubscription(
        id: 'sub_1',
        appId: 1,
        collectionId: 10,
        connectionId: $connId,
        channelToken: 'phase2-remove-channel-1-1234567890123456789',
        queryDto: $dto,
        credential: new \App\Realtime\RealtimeCredentialReference('dashboard_user', 1),
        createdAt: now()->toISOString(),
    );
    $sub2 = new \App\Realtime\RealtimeSubscription(
        id: 'sub_2',
        appId: 1,
        collectionId: 10,
        connectionId: $connId,
        channelToken: 'phase2-remove-channel-2-1234567890123456789',
        queryDto: $dto,
        credential: new \App\Realtime\RealtimeCredentialReference('dashboard_user', 1),
        createdAt: now()->toISOString(),
    );

    $manager->subscribe($sub1);
    $manager->subscribe($sub2);

    expect($manager->findForCollection(1, 10))->toHaveCount(2);

    $manager->removeByConnection($connId);

    expect($manager->findForCollection(1, 10))->toHaveCount(0);
});

// ═══════════════════════════════════════════════════════════
// Queued Listeners
// ═══════════════════════════════════════════════════════════

test('RecordVersionHistory implements ShouldQueue', function () {
    expect(new RecordVersionHistory)->toBeInstanceOf(\Illuminate\Contracts\Queue\ShouldQueue::class);
});

test('CreateCollectionPartition implements ShouldQueue', function () {
    expect(new CreateCollectionPartition(app(\App\Support\Database\PartitionManager::class)))
        ->toBeInstanceOf(\Illuminate\Contracts\Queue\ShouldQueue::class);
});
