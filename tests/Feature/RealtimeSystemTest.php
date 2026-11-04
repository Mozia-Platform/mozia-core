<?php

use App\Enums\AppKeyType;
use App\Events\RecordCreated;
use App\Events\RecordDeleted;
use App\Events\RecordUpdated;
use App\Models\User;
use App\Realtime\RealtimeCredentialReference;
use App\Realtime\RealtimeEventBroadcaster;
use App\Realtime\RealtimeQueryMatcher;
use App\Realtime\RealtimeRecordEvent;
use App\Realtime\RealtimeSubscription;
use App\Realtime\RealtimeSubscriptionManager;
use App\Support\PrincipalDTO;
use App\Support\Query\Operators;
use App\Support\Query\QueryDTO;
use Illuminate\Support\Facades\Event;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

beforeEach(function (): void {
    // PROD-01: these assert on subscription authorization, which needs a deployment
    // that can serve realtime at all.
    enableRealtimeTransport();
});

function realtimeContext(): array
{
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'messages',
        'schema' => null,
    ]);

    return [$user, $app, $collection];
}

// --- Subscribe / Unsubscribe API ---

test('subscribe to collection returns subscription_id and channel', function () {
    [$user, $app, $collection] = realtimeContext();

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/realtime/subscribe", [
            'collection' => 'messages',
        ]);

    $response->assertCreated();
    expect($response->json('data.subscription_id'))->toStartWith('sub_');
    expect($response->json('data.channel'))->toMatch('/^private-realtime\.[A-Za-z0-9]{48}$/');
    expect($response->json('data.collection'))->toBe('messages');
});

test('subscribe with where conditions', function () {
    [$user, $app] = realtimeContext();

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/realtime/subscribe", [
            'collection' => 'messages',
            'where' => ['roomId' => 123],
        ]);

    $response->assertCreated();
    expect($response->json('data.subscription_id'))->toStartWith('sub_');
});

test('subscribe with order param', function () {
    [$user, $app] = realtimeContext();

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/realtime/subscribe", [
            'collection' => 'messages',
            'order' => '-createdAt',
        ]);

    $response->assertCreated();
});

test('subscribe to nonexistent collection returns 404', function () {
    [$user, $app] = realtimeContext();

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/realtime/subscribe", [
            'collection' => 'nonexistent',
        ]);

    $response->assertNotFound();
});

test('subscribe requires collection field', function () {
    [$user, $app] = realtimeContext();

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/realtime/subscribe", []);

    $response->assertUnprocessable();
});

test('unsubscribe removes subscription', function () {
    [$user, $app, $collection] = realtimeContext();

    $subResponse = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/realtime/subscribe", [
            'collection' => 'messages',
        ]);

    $subId = $subResponse->json('data.subscription_id');

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/realtime/unsubscribe", [
            'subscription_id' => $subId,
            'collection' => 'messages',
        ]);

    $response->assertOk();
    expect($response->json('data.message'))->toBe('Unsubscribed successfully.');
});

test('unsubscribe with invalid subscription_id returns 404', function () {
    [$user, $app] = realtimeContext();

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/realtime/unsubscribe", [
            'subscription_id' => 'sub_nonexistent',
            'collection' => 'messages',
        ]);

    $response->assertNotFound();
});

test('heartbeat reports active connection after subscribe and inactive after disconnect', function () {
    [$user, $app] = realtimeContext();

    $connectionId = 'conn-heartbeat-api';

    $this->actingAs($user, 'sanctum')
        ->withHeader('X-Connection-Id', $connectionId)
        ->postJson("/api/apps/{$app->id}/realtime/subscribe", [
            'collection' => 'messages',
        ])
        ->assertCreated();

    $this->actingAs($user, 'sanctum')
        ->withHeader('X-Connection-Id', $connectionId)
        ->postJson("/api/apps/{$app->id}/realtime/heartbeat")
        ->assertOk()
        ->assertJsonPath('data.active', true);

    $this->actingAs($user, 'sanctum')
        ->withHeader('X-Connection-Id', $connectionId)
        ->postJson("/api/apps/{$app->id}/realtime/disconnect")
        ->assertOk();

    $this->actingAs($user, 'sanctum')
        ->withHeader('X-Connection-Id', $connectionId)
        ->postJson("/api/apps/{$app->id}/realtime/heartbeat")
        ->assertOk()
        ->assertJsonPath('data.active', false);
});

// --- Subscription Manager ---

test('subscription manager registers and finds subscriptions', function () {
    $manager = app(RealtimeSubscriptionManager::class);

    $dto = new QueryDTO(conditions: [['field' => 'roomId', 'operator' => Operators::Eq, 'value' => 42]]);

    $sub = new RealtimeSubscription(
        id: 'sub_test123',
        appId: 1,
        collectionId: 10,
        connectionId: 'conn_abc',
        channelToken: 'manager-channel-1234567890123456789012345678',
        queryDto: $dto,
        credential: new RealtimeCredentialReference('dashboard_user', 1),
        createdAt: now()->toISOString(),
    );

    $manager->subscribe($sub);

    $found = $manager->findForCollection(1, 10);
    expect($found)->toHaveCount(1);
    expect($found[0]->id)->toBe('sub_test123');
});

test('subscription manager removes subscription', function () {
    $manager = app(RealtimeSubscriptionManager::class);

    $dto = new QueryDTO;

    $sub = new RealtimeSubscription(
        id: 'sub_remove_me',
        appId: 1,
        collectionId: 20,
        connectionId: 'conn_xyz',
        channelToken: 'remove-channel-12345678901234567890123456789',
        queryDto: $dto,
        credential: new RealtimeCredentialReference('dashboard_user', 1),
        createdAt: now()->toISOString(),
    );

    $manager->subscribe($sub);
    expect($manager->findForCollection(1, 20))->toHaveCount(1);

    $manager->unsubscribe(1, 20, 'sub_remove_me');
    expect($manager->findForCollection(1, 20))->toHaveCount(0);
});

test('subscription manager generates unique IDs', function () {
    $id1 = RealtimeSubscriptionManager::generateId();
    $id2 = RealtimeSubscriptionManager::generateId();

    expect($id1)->toStartWith('sub_');
    expect($id2)->toStartWith('sub_');
    expect($id1)->not->toBe($id2);
});

// --- Query Matcher ---

test('query matcher matches record with $eq condition', function () {
    $matcher = new RealtimeQueryMatcher;

    $record = new Record;
    $record->data = ['category' => 'books', 'price' => 25];

    $query = new QueryDTO(conditions: [
        ['field' => 'category', 'operator' => Operators::Eq, 'value' => 'books'],
    ]);

    expect($matcher->matches($record, $query))->toBeTrue();
});

test('query matcher rejects non-matching record', function () {
    $matcher = new RealtimeQueryMatcher;

    $record = new Record;
    $record->data = ['category' => 'music'];

    $query = new QueryDTO(conditions: [
        ['field' => 'category', 'operator' => Operators::Eq, 'value' => 'books'],
    ]);

    expect($matcher->matches($record, $query))->toBeFalse();
});

test('query matcher handles $gt operator', function () {
    $matcher = new RealtimeQueryMatcher;

    $record = new Record;
    $record->data = ['price' => 150];

    $query = new QueryDTO(conditions: [
        ['field' => 'price', 'operator' => Operators::Gt, 'value' => 100],
    ]);

    expect($matcher->matches($record, $query))->toBeTrue();
});

test('query matcher handles $in operator', function () {
    $matcher = new RealtimeQueryMatcher;

    $record = new Record;
    $record->data = ['status' => 'active'];

    $query = new QueryDTO(conditions: [
        ['field' => 'status', 'operator' => Operators::In, 'value' => ['active', 'pending']],
    ]);

    expect($matcher->matches($record, $query))->toBeTrue();
});

test('query matcher handles $exists operator', function () {
    $matcher = new RealtimeQueryMatcher;

    $record = new Record;
    $record->data = ['title' => 'Hello'];

    $queryExists = new QueryDTO(conditions: [
        ['field' => 'title', 'operator' => Operators::Exists, 'value' => true],
    ]);
    expect($matcher->matches($record, $queryExists))->toBeTrue();

    $queryNotExists = new QueryDTO(conditions: [
        ['field' => 'missing_field', 'operator' => Operators::Exists, 'value' => false],
    ]);
    expect($matcher->matches($record, $queryNotExists))->toBeTrue();
});

test('query matcher handles $regex operator', function () {
    $matcher = new RealtimeQueryMatcher;

    $record = new Record;
    $record->data = ['email' => 'test@example.com'];

    $query = new QueryDTO(conditions: [
        ['field' => 'email', 'operator' => Operators::Regex, 'value' => '^test@'],
    ]);

    expect($matcher->matches($record, $query))->toBeTrue();
});

test('query matcher handles multiple conditions with AND logic', function () {
    $matcher = new RealtimeQueryMatcher;

    $record = new Record;
    $record->data = ['category' => 'books', 'price' => 50];

    $query = new QueryDTO(conditions: [
        ['field' => 'category', 'operator' => Operators::Eq, 'value' => 'books'],
        ['field' => 'price', 'operator' => Operators::Gt, 'value' => 100],
    ]);

    expect($matcher->matches($record, $query))->toBeFalse();
});

test('query matcher with empty conditions matches all records', function () {
    $matcher = new RealtimeQueryMatcher;

    $record = new Record;
    $record->data = ['anything' => 'value'];

    $query = new QueryDTO;

    expect($matcher->matches($record, $query))->toBeTrue();
});

// --- Realtime Event Broadcaster ---

test('broadcaster dispatches RealtimeRecordEvent for matching subscriptions', function () {
    Event::fake([RealtimeRecordEvent::class]);

    [$user, $app, $collection] = realtimeContext();

    $manager = app(RealtimeSubscriptionManager::class);
    $sub = new RealtimeSubscription(
        id: 'sub_broadcast_test',
        appId: $app->id,
        collectionId: $collection->id,
        connectionId: 'conn_1',
        channelToken: 'broadcast-channel-1-12345678901234567890123',
        queryDto: new QueryDTO,
        credential: new RealtimeCredentialReference('dashboard_user', $user->id),
        createdAt: now()->toISOString(),
    );
    $manager->subscribe($sub);

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['text' => 'Hello'],
    ]);

    $broadcaster = app(RealtimeEventBroadcaster::class);
    $broadcaster->handle(new RecordCreated($app, $record));

    Event::assertDispatched(RealtimeRecordEvent::class, function ($event) {
        return $event->payload['type'] === 'record.created';
    });
});

test('broadcaster skips subscriptions that dont match query', function () {
    Event::fake([RealtimeRecordEvent::class]);

    [$user, $app, $collection] = realtimeContext();

    $manager = app(RealtimeSubscriptionManager::class);
    $sub = new RealtimeSubscription(
        id: 'sub_no_match',
        appId: $app->id,
        collectionId: $collection->id,
        connectionId: 'conn_2',
        channelToken: 'broadcast-channel-2-12345678901234567890123',
        queryDto: new QueryDTO(conditions: [
            ['field' => 'roomId', 'operator' => Operators::Eq, 'value' => 999],
        ]),
        credential: new RealtimeCredentialReference('dashboard_user', $user->id),
        createdAt: now()->toISOString(),
    );
    $manager->subscribe($sub);

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['roomId' => 123],
    ]);

    $broadcaster = app(RealtimeEventBroadcaster::class);
    $broadcaster->handle(new RecordCreated($app, $record));

    Event::assertNotDispatched(RealtimeRecordEvent::class);
});

test('broadcaster respects ACL restrictions', function () {
    Event::fake([RealtimeRecordEvent::class]);

    [$user, $app, $collection] = realtimeContext();

    $manager = app(RealtimeSubscriptionManager::class);
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);
    $session = AppSession::factory()->create(['app_id' => $app->id, 'app_user_id' => $appUser->id]);

    $sub = new RealtimeSubscription(
        id: 'sub_acl_test',
        appId: $app->id,
        collectionId: $collection->id,
        connectionId: 'conn_3',
        channelToken: 'broadcast-channel-3-12345678901234567890123',
        queryDto: new QueryDTO,
        credential: new RealtimeCredentialReference('app_session', $session->id),
        createdAt: now()->toISOString(),
    );
    $manager->subscribe($sub);

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['secret' => 'data'],
        'acl' => ['read' => ['users' => [999999]]],
    ]);

    $broadcaster = app(RealtimeEventBroadcaster::class);
    $broadcaster->handle(new RecordCreated($app, $record));

    Event::assertNotDispatched(RealtimeRecordEvent::class);
});

test('broadcaster allows master key through ACL', function () {
    Event::fake([RealtimeRecordEvent::class]);

    [$user, $app, $collection] = realtimeContext();

    $manager = app(RealtimeSubscriptionManager::class);
    $key = AppKey::factory()->ofType(AppKeyType::MasterKey)->create(['app_id' => $app->id]);

    $sub = new RealtimeSubscription(
        id: 'sub_master_test',
        appId: $app->id,
        collectionId: $collection->id,
        connectionId: 'conn_4',
        channelToken: 'broadcast-channel-4-12345678901234567890123',
        queryDto: new QueryDTO,
        credential: new RealtimeCredentialReference('app_key', $key->id),
        createdAt: now()->toISOString(),
    );
    $manager->subscribe($sub);

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['secret' => 'data'],
        'acl' => ['read' => ['users' => [1]]],
    ]);

    $broadcaster = app(RealtimeEventBroadcaster::class);
    $broadcaster->handle(new RecordCreated($app, $record));

    Event::assertDispatched(RealtimeRecordEvent::class);
});

test('broadcaster handles update events', function () {
    Event::fake([RealtimeRecordEvent::class]);

    [$user, $app, $collection] = realtimeContext();

    $manager = app(RealtimeSubscriptionManager::class);
    $sub = new RealtimeSubscription(
        id: 'sub_update',
        appId: $app->id,
        collectionId: $collection->id,
        connectionId: 'conn_5',
        channelToken: 'broadcast-channel-5-12345678901234567890123',
        queryDto: new QueryDTO,
        credential: new RealtimeCredentialReference('dashboard_user', $user->id),
        createdAt: now()->toISOString(),
    );
    $manager->subscribe($sub);

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
    ]);

    $broadcaster = app(RealtimeEventBroadcaster::class);
    $broadcaster->handle(new RecordUpdated($app, $record));

    Event::assertDispatched(RealtimeRecordEvent::class, function ($event) {
        return $event->payload['type'] === 'record.updated';
    });
});

test('broadcaster handles delete events', function () {
    Event::fake([RealtimeRecordEvent::class]);

    [$user, $app, $collection] = realtimeContext();

    $manager = app(RealtimeSubscriptionManager::class);
    $sub = new RealtimeSubscription(
        id: 'sub_delete',
        appId: $app->id,
        collectionId: $collection->id,
        connectionId: 'conn_6',
        channelToken: 'broadcast-channel-6-12345678901234567890123',
        queryDto: new QueryDTO,
        credential: new RealtimeCredentialReference('dashboard_user', $user->id),
        createdAt: now()->toISOString(),
    );
    $manager->subscribe($sub);

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
    ]);

    $broadcaster = app(RealtimeEventBroadcaster::class);
    $broadcaster->handle(new RecordDeleted($app, $record));

    Event::assertDispatched(RealtimeRecordEvent::class, function ($event) {
        return $event->payload['type'] === 'record.deleted';
    });
});

// --- Subscription Serialization ---

test('subscription serializes and deserializes correctly', function () {
    $dto = new QueryDTO(
        conditions: [['field' => 'status', 'operator' => Operators::Eq, 'value' => 'active']],
        orders: [['field' => 'createdAt', 'direction' => 'desc']],
        limit: 50,
    );

    $sub = new RealtimeSubscription(
        id: 'sub_serial',
        appId: 5,
        collectionId: 10,
        connectionId: 'conn_test',
        channelToken: 'serial-channel-12345678901234567890123456789',
        queryDto: $dto,
        credential: new RealtimeCredentialReference('app_session', 42),
        createdAt: '2026-01-01T00:00:00Z',
    );

    $array = $sub->toArray();
    $restored = RealtimeSubscription::fromArray($array);

    expect($restored->id)->toBe('sub_serial');
    expect($restored->appId)->toBe(5);
    expect($restored->collectionId)->toBe(10);
    expect($restored->credential->id)->toBe(42);
    expect($restored->queryDto->limit)->toBe(50);
});

// --- Connection Registry ---

test('connection registry registers and resolves principals', function () {
    $registry = app(\App\Realtime\RealtimeConnectionRegistry::class);

    $principal = new PrincipalDTO(type: 'app_user', appId: 1, appUserId: 42);

    $registry->register('conn_test_123', $principal);

    $resolved = $registry->resolve('conn_test_123');
    expect($resolved)->not->toBeNull();
    expect($resolved->type)->toBe('app_user');
    expect($resolved->appUserId)->toBe(42);
});

test('connection registry returns null for unknown connection', function () {
    $registry = app(\App\Realtime\RealtimeConnectionRegistry::class);

    expect($registry->resolve('nonexistent'))->toBeNull();
});

test('connection registry removes connections', function () {
    $registry = app(\App\Realtime\RealtimeConnectionRegistry::class);

    $principal = new PrincipalDTO(type: 'key', appId: 1, isMasterKey: true);
    $registry->register('conn_remove', $principal);

    expect($registry->resolve('conn_remove'))->not->toBeNull();

    $registry->remove('conn_remove');
    expect($registry->resolve('conn_remove'))->toBeNull();
});
