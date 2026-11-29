<?php

use App\Enums\AppKeyType;
use App\Events\RecordUpdated;
use App\Jobs\BroadcastRealtimeEventJob;
use App\Models\User;
use App\Realtime\RealtimeCredentialReference;
use App\Realtime\RealtimeRecordEvent;
use App\Realtime\RealtimeSubscription;
use App\Realtime\RealtimeSubscriptionManager;
use App\Support\Query\Operators;
use App\Support\Query\QueryDTO;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Apps\app\Services\AppKeyService;
use Modules\Apps\app\Services\AppSessionService;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

function realtimeSecurityApp(string $collectionName = 'messages'): array
{
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);
    // Opted in to app-user reads (FIX-02B). Collections are server-only by default;
    // these tests are about what realtime does for a subscriber who is already past
    // that gate. The gate itself is covered by Fix02bCollectionAuthorizationTest.
    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => $collectionName,
        'schema' => null,
        'app_user_permissions' => ['read' => true],
    ]);

    return [$owner, $app, $collection];
}

function realtimeSecuritySession(App $app, AppUser $appUser, string $token): AppSession
{
    return AppSession::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
        'token_hash' => AppSession::hashToken($token),
        'expires_at' => now()->addHour(),
    ]);
}

function realtimeSecuritySubscription(
    App $app,
    Collection $collection,
    RealtimeCredentialReference $credential,
    string $id,
    string $channelToken,
    string $connectionId,
    array $conditions = [],
): RealtimeSubscription {
    return new RealtimeSubscription(
        id: $id,
        appId: $app->id,
        collectionId: $collection->id,
        connectionId: $connectionId,
        channelToken: $channelToken,
        queryDto: new QueryDTO(conditions: $conditions),
        credential: $credential,
        createdAt: now()->toISOString(),
    );
}

function handleRealtimeSecurityJob(App $app, Collection $collection, Record $record, string $eventType = 'record.created', ?array $previous = null): void
{
    $snapshot = [
        'id' => $record->id,
        'collection_id' => $collection->id,
        'data' => $record->data ?? [],
        'acl' => $record->acl,
        'created_at' => $record->created_at?->toISOString(),
        'updated_at' => $record->updated_at?->toISOString(),
    ];

    app()->call([
        new BroadcastRealtimeEventJob($app->id, $collection->id, $eventType, $snapshot, $previous),
        'handle',
    ]);
}

function capturedRealtimeEvents(): array
{
    return collect(Event::dispatched(RealtimeRecordEvent::class))
        ->map(fn (array $dispatch): RealtimeRecordEvent => $dispatch[0])
        ->all();
}

beforeEach(function (): void {
    enableRealtimeTransport();
    // Not Cache::flush(): on redis that is FLUSHDB against whatever database the suite
    // is pointed at. Tests\TestCase namespaces every test's cache keys, so this test
    // already starts clean without destroying anything it does not own.
    Event::fake([RealtimeRecordEvent::class]);
});

it('binds mixed SDK credentials to the narrower app session identity', function (): void {
    [, $app, $collection] = realtimeSecurityApp();
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);
    $session = realtimeSecuritySession($app, $appUser, 'session-precedence');
    $key = AppKey::factory()->ofType(AppKeyType::JavascriptKey)->create(['app_id' => $app->id]);

    $this->withHeaders([
        'X-Mozia-App-Key' => $key->rawKey,
        'X-Mozia-Session-Token' => 'session-precedence',
        'X-Connection-Id' => 'conn-precedence',
    ])->postJson("/api/apps/{$app->id}/realtime/subscribe", [
        'collection' => $collection->name,
    ])->assertCreated();

    $subscriptions = app(RealtimeSubscriptionManager::class)->findForCollection($app->id, $collection->id);
    expect($subscriptions)->toHaveCount(1)
        ->and($subscriptions[0]->credential->type)->toBe(RealtimeCredentialReference::APP_SESSION)
        ->and($subscriptions[0]->credential->id)->toBe($session->id);
});

it('isolates two users with different filters and redacts field ACLs per recipient', function (): void {
    [, $app, $collection] = realtimeSecurityApp();
    $userA = AppUser::factory()->create(['app_id' => $app->id]);
    $userB = AppUser::factory()->create(['app_id' => $app->id]);
    $sessionA = realtimeSecuritySession($app, $userA, 'session-a');
    $sessionB = realtimeSecuritySession($app, $userB, 'session-b');

    $manager = app(RealtimeSubscriptionManager::class);
    $manager->subscribe(realtimeSecuritySubscription(
        $app,
        $collection,
        new RealtimeCredentialReference('app_session', $sessionA->id),
        'sub-user-a',
        'channel-user-a-123456789012345678901234',
        'connection-a',
        [['field' => 'room', 'operator' => Operators::Eq, 'value' => 'alpha']],
    ));
    $manager->subscribe(realtimeSecuritySubscription(
        $app,
        $collection,
        new RealtimeCredentialReference('app_session', $sessionB->id),
        'sub-user-b',
        'channel-user-b-123456789012345678901234',
        'connection-b',
        [['field' => 'room', 'operator' => Operators::Eq, 'value' => 'beta']],
    ));

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['room' => 'alpha', 'body' => 'visible', 'secret' => 'only-a-must-not-see'],
        'acl' => [
            'read' => ['app_users' => [$userA->id]],
            'field_access' => ['hidden_fields' => ['app_users' => [(string) $userA->id => ['secret']]]],
        ],
    ]);

    handleRealtimeSecurityJob($app, $collection, $record);

    $events = capturedRealtimeEvents();
    expect($events)->toHaveCount(1)
        ->and($events[0]->subscriptionId)->toBe('sub-user-a')
        ->and($events[0]->payload['record']['data'])->toBe(['room' => 'alpha', 'body' => 'visible'])
        ->and($events[0]->payload['record'])->not->toHaveKey('acl')
        ->and($events[0]->broadcastOn()[0])->toBeInstanceOf(PrivateChannel::class)
        ->and($events[0]->broadcastOn()[0]->name)->toBe('private-realtime.channel-user-a-123456789012345678901234');
});

it('never fans a matched event out to another subscription on the same collection', function (): void {
    [, $app, $collection] = realtimeSecurityApp();
    $keyA = AppKey::factory()->ofType(AppKeyType::MasterKey)->create(['app_id' => $app->id]);
    $keyB = AppKey::factory()->ofType(AppKeyType::MasterKey)->create(['app_id' => $app->id]);
    $manager = app(RealtimeSubscriptionManager::class);

    $manager->subscribe(realtimeSecuritySubscription($app, $collection, new RealtimeCredentialReference('app_key', $keyA->id), 'sub-a', 'channel-a-1234567890123456789012345678', 'conn-a'));
    $manager->subscribe(realtimeSecuritySubscription($app, $collection, new RealtimeCredentialReference('app_key', $keyB->id), 'sub-b', 'channel-b-1234567890123456789012345678', 'conn-b', [
        ['field' => 'tenant', 'operator' => Operators::Eq, 'value' => 'other'],
    ]));

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['tenant' => 'target'],
    ]);

    handleRealtimeSecurityJob($app, $collection, $record);

    $events = capturedRealtimeEvents();
    expect($events)->toHaveCount(1)
        ->and($events[0]->subscriptionId)->toBe('sub-a')
        ->and($events[0]->broadcastOn()[0]->name)->toBe('private-realtime.channel-a-1234567890123456789012345678');
});

it('does not allow a query on a hidden field to become an inference oracle', function (): void {
    [, $app, $collection] = realtimeSecurityApp();
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);
    $session = realtimeSecuritySession($app, $appUser, 'session-hidden-query');
    app(RealtimeSubscriptionManager::class)->subscribe(realtimeSecuritySubscription(
        $app,
        $collection,
        new RealtimeCredentialReference('app_session', $session->id),
        'sub-hidden-query',
        'hiddenquerychanneltoken123456789012345678',
        'conn-hidden-query',
        [['field' => 'secret', 'operator' => Operators::Eq, 'value' => 'matched-value']],
    ));

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'visible', 'secret' => 'matched-value'],
        'acl' => [
            'read' => ['app_users' => [$appUser->id]],
            'field_access' => ['hidden_fields' => ['app_users' => [(string) $appUser->id => ['secret']]]],
        ],
    ]);

    handleRealtimeSecurityJob($app, $collection, $record);

    expect(capturedRealtimeEvents())->toBeEmpty();
});

it('rejects channel authorization across principals apps connections and opaque channels', function (): void {
    [, $appA, $collectionA] = realtimeSecurityApp('messages-a');
    [, $appB] = realtimeSecurityApp('messages-b');
    $keyA = AppKey::factory()->ofType(AppKeyType::RestApiKey)->create(['app_id' => $appA->id]);
    $keyB = AppKey::factory()->ofType(AppKeyType::RestApiKey)->create(['app_id' => $appB->id]);
    $manager = app(RealtimeSubscriptionManager::class);
    $subscription = realtimeSecuritySubscription($appA, $collectionA, new RealtimeCredentialReference('app_key', $keyA->id), 'sub-owned', 'opaque-channel-token-123456789012345678', 'conn-owned');
    $manager->subscribe($subscription);

    $payload = ['socket_id' => '123.456', 'channel_name' => $subscription->privateChannelName()];

    $this->withHeaders(['X-Mozia-App-Key' => $keyB->rawKey, 'X-Connection-Id' => 'conn-owned'])
        ->postJson("/api/apps/{$appB->id}/broadcasting/auth", $payload)
        ->assertForbidden();

    $this->withHeaders(['X-Mozia-App-Key' => $keyA->rawKey, 'X-Connection-Id' => 'conn-stolen'])
        ->postJson("/api/apps/{$appA->id}/broadcasting/auth", $payload)
        ->assertForbidden();

    $this->withHeaders(['X-Mozia-App-Key' => $keyA->rawKey, 'X-Connection-Id' => 'conn-owned'])
        ->postJson("/api/apps/{$appA->id}/broadcasting/auth", [
            'socket_id' => '123.456',
            'channel_name' => 'private-realtime.guessed-sub-owned',
        ])
        ->assertForbidden();
});

it('authorizes only the bound principal on its opaque private channel', function (): void {
    config()->set('broadcasting.default', 'pusher');
    config()->set('broadcasting.connections.pusher.key', 'reverb-test-key');
    config()->set('broadcasting.connections.pusher.secret', 'reverb-test-secret');
    config()->set('broadcasting.connections.pusher.app_id', 'reverb-test-app-id');

    [, $app, $collection] = realtimeSecurityApp();
    $key = AppKey::factory()->ofType(AppKeyType::RestApiKey)->create(['app_id' => $app->id]);
    $subscription = realtimeSecuritySubscription($app, $collection, new RealtimeCredentialReference('app_key', $key->id), 'sub-authorized', 'authorized-channel-token-1234567890123456', 'conn-authorized');
    app(RealtimeSubscriptionManager::class)->subscribe($subscription);

    $this->withHeaders(['X-Mozia-App-Key' => $key->rawKey, 'X-Connection-Id' => 'conn-authorized'])
        ->postJson("/api/apps/{$app->id}/broadcasting/auth", [
            'socket_id' => '123.456',
            'channel_name' => $subscription->privateChannelName(),
        ])
        ->assertOk()
        ->assertJsonStructure(['auth']);
});

it('denies authorization and event delivery immediately after API key revocation', function (): void {
    [, $app, $collection] = realtimeSecurityApp();
    $key = AppKey::factory()->ofType(AppKeyType::RestApiKey)->create(['app_id' => $app->id]);
    $subscription = realtimeSecuritySubscription($app, $collection, new RealtimeCredentialReference('app_key', $key->id), 'sub-revoked-key', 'revoked-key-channel-123456789012345678', 'conn-key');
    app(RealtimeSubscriptionManager::class)->subscribe($subscription);
    app(AppKeyService::class)->revoke($key);

    expect(app(RealtimeSubscriptionManager::class)->findForCollection($app->id, $collection->id))->toBeEmpty();

    $this->withHeaders(['X-Mozia-App-Key' => $key->rawKey, 'X-Connection-Id' => 'conn-key'])
        ->postJson("/api/apps/{$app->id}/broadcasting/auth", [
            'socket_id' => '123.456',
            'channel_name' => $subscription->privateChannelName(),
        ])
        ->assertUnauthorized();

    $record = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $collection->id]);
    handleRealtimeSecurityJob($app, $collection, $record);

    expect(capturedRealtimeEvents())->toBeEmpty()
        ->and(app(RealtimeSubscriptionManager::class)->findForCollection($app->id, $collection->id))->toBeEmpty();
});

it('denies expired and logged out sessions even when the app key remains valid', function (): void {
    [, $app, $collection] = realtimeSecurityApp();
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);
    $session = realtimeSecuritySession($app, $appUser, 'session-revoked');
    $key = AppKey::factory()->ofType(AppKeyType::JavascriptKey)->create(['app_id' => $app->id]);
    $subscription = realtimeSecuritySubscription($app, $collection, new RealtimeCredentialReference('app_session', $session->id), 'sub-session', 'session-channel-1234567890123456789012', 'conn-session');
    app(RealtimeSubscriptionManager::class)->subscribe($subscription);
    app(AppSessionService::class)->revoke($session);

    expect(app(RealtimeSubscriptionManager::class)->findForCollection($app->id, $collection->id))->toBeEmpty();

    $this->withHeaders([
        'X-Mozia-App-Key' => $key->rawKey,
        'X-Mozia-Session-Token' => 'session-revoked',
        'X-Connection-Id' => 'conn-session',
    ])->postJson("/api/apps/{$app->id}/broadcasting/auth", [
        'socket_id' => '123.456',
        'channel_name' => $subscription->privateChannelName(),
    ])->assertUnauthorized();

    $record = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $collection->id]);
    handleRealtimeSecurityJob($app, $collection, $record);

    expect(capturedRealtimeEvents())->toBeEmpty();
});

it('purges an expired session before the next protected event', function (): void {
    [, $app, $collection] = realtimeSecurityApp();
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);
    $session = realtimeSecuritySession($app, $appUser, 'session-expired');
    app(RealtimeSubscriptionManager::class)->subscribe(realtimeSecuritySubscription($app, $collection, new RealtimeCredentialReference('app_session', $session->id), 'sub-expired', 'expiredsessionchannel123456789012345678', 'conn-expired'));
    $session->update(['expires_at' => now()->subSecond()]);

    $record = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $collection->id]);
    handleRealtimeSecurityJob($app, $collection, $record);

    expect(capturedRealtimeEvents())->toBeEmpty()
        ->and(app(RealtimeSubscriptionManager::class)->findForCollection($app->id, $collection->id))->toBeEmpty();
});

it('does not accept another same-app key as proof for a stolen subscription id', function (): void {
    [, $app, $collection] = realtimeSecurityApp();
    $ownerKey = AppKey::factory()->ofType(AppKeyType::RestApiKey)->create(['app_id' => $app->id]);
    $attackerKey = AppKey::factory()->ofType(AppKeyType::RestApiKey)->create(['app_id' => $app->id]);
    app(RealtimeSubscriptionManager::class)->subscribe(realtimeSecuritySubscription($app, $collection, new RealtimeCredentialReference('app_key', $ownerKey->id), 'sub-stolen-id', 'stolensubscriptionchannel123456789012345', 'conn-owner'));

    $this->withHeaders(['X-Mozia-App-Key' => $attackerKey->rawKey])
        ->postJson("/api/apps/{$app->id}/realtime/unsubscribe", [
            'collection' => $collection->name,
            'subscription_id' => 'sub-stolen-id',
        ])->assertNotFound();

    expect(app(RealtimeSubscriptionManager::class)->findForCollection($app->id, $collection->id))->toHaveCount(1);
});

it('revalidates dashboard membership and record read permission before emission', function (): void {
    [$owner, $app, $collection] = realtimeSecurityApp();
    $member = User::factory()->create();
    $app->users()->attach($member->id, ['role' => 'viewer']);
    $subscription = realtimeSecuritySubscription($app, $collection, new RealtimeCredentialReference('dashboard_user', $member->id), 'sub-member', 'member-channel-12345678901234567890123', 'conn-member');
    app(RealtimeSubscriptionManager::class)->subscribe($subscription);
    $app->users()->detach($member->id);

    $record = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $collection->id]);
    handleRealtimeSecurityJob($app, $collection, $record);

    expect($owner->id)->not->toBe($member->id)
        ->and(capturedRealtimeEvents())->toBeEmpty();
});

it('emits a minimal removal when an update removes query or ACL visibility', function (): void {
    [, $app, $collection] = realtimeSecurityApp();
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);
    $session = realtimeSecuritySession($app, $appUser, 'session-transition');
    $subscription = realtimeSecuritySubscription(
        $app,
        $collection,
        new RealtimeCredentialReference('app_session', $session->id),
        'sub-transition',
        'transition-channel-123456789012345678',
        'conn-transition',
        [['field' => 'status', 'operator' => Operators::Eq, 'value' => 'visible']],
    );
    app(RealtimeSubscriptionManager::class)->subscribe($subscription);

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['status' => 'hidden', 'secret' => 'must-not-leak'],
        'acl' => ['read' => ['app_users' => [$appUser->id]]],
    ]);
    $previous = [
        'id' => $record->id,
        'collection_id' => $collection->id,
        'data' => ['status' => 'visible', 'secret' => 'old-secret'],
        'acl' => ['read' => ['app_users' => [$appUser->id]]],
        'created_at' => $record->created_at?->toISOString(),
        'updated_at' => $record->updated_at?->subSecond()->toISOString(),
    ];

    handleRealtimeSecurityJob($app, $collection, $record, 'record.updated', $previous);

    $events = capturedRealtimeEvents();
    expect($events)->toHaveCount(1)
        ->and($events[0]->payload['type'])->toBe('record.removed')
        ->and($events[0]->payload['record'])->toBe(['id' => $record->id]);
});

it('uses a pre-delete snapshot without leaking ACL internals and suppresses replayed events', function (): void {
    [, $app, $collection] = realtimeSecurityApp();
    $key = AppKey::factory()->ofType(AppKeyType::MasterKey)->create(['app_id' => $app->id]);
    app(RealtimeSubscriptionManager::class)->subscribe(realtimeSecuritySubscription($app, $collection, new RealtimeCredentialReference('app_key', $key->id), 'sub-delete', 'delete-channel-1234567890123456789012', 'conn-delete'));
    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'before delete'],
        'acl' => ['read' => ['app_users' => [999]]],
    ]);

    handleRealtimeSecurityJob($app, $collection, $record, 'record.deleted');
    handleRealtimeSecurityJob($app, $collection, $record, 'record.deleted');

    $events = capturedRealtimeEvents();
    expect($events)->toHaveCount(1)
        ->and($events[0]->payload['record']['data'])->toBe(['title' => 'before delete'])
        ->and($events[0]->payload['record'])->not->toHaveKey('acl');
});

it('reuses credential revalidation within one secure fanout job', function (): void {
    [, $app, $collection] = realtimeSecurityApp();
    $key = AppKey::factory()->ofType(AppKeyType::MasterKey)->create(['app_id' => $app->id]);
    $manager = app(RealtimeSubscriptionManager::class);

    foreach (range(1, 50) as $index) {
        $manager->subscribe(realtimeSecuritySubscription(
            $app,
            $collection,
            new RealtimeCredentialReference('app_key', $key->id),
            'sub-fanout-'.$index,
            str_pad('fanout'.$index, 40, 'x'),
            'conn-fanout-'.$index,
        ));
    }

    $record = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $collection->id]);
    DB::flushQueryLog();
    DB::enableQueryLog();

    handleRealtimeSecurityJob($app, $collection, $record);

    // The table name as each grammar quotes it: "app_keys" on PostgreSQL, `app_keys` on
    // MySQL and MariaDB (the double-quoted match found nothing there: 0 for 1).
    $credentialQueries = collect(DB::getQueryLog())
        ->filter(fn (array $query): bool => preg_match('/(["`])app_keys\1/', $query['query']) === 1);

    expect(capturedRealtimeEvents())->toHaveCount(50)
        ->and($credentialQueries)->toHaveCount(1);
});

it('records the previous snapshot when the record service dispatches an update', function (): void {
    [, $app, $collection] = realtimeSecurityApp();
    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['status' => 'before'],
    ]);

    Event::fake([RecordUpdated::class]);
    app(Modules\Records\app\Services\RecordService::class)->update(
        $record,
        ['data' => ['status' => 'after']],
        app: $app,
        collection: $collection,
    );

    Event::assertDispatched(RecordUpdated::class, fn (RecordUpdated $event): bool => $event->previousRecordSnapshot['data']['status'] === 'before');
});

/*
|--------------------------------------------------------------------------
| QA-01: the auth response has to be a signature the protocol accepts
|--------------------------------------------------------------------------
*/

it('signs a channel authorization in the hex encoding the pusher protocol requires', function (): void {
    [, $app, $collection] = realtimeSecurityApp();
    $key = AppKey::factory()->ofType(AppKeyType::MasterKey)->create(['app_id' => $app->id]);
    $subscription = realtimeSecuritySubscription(
        $app,
        $collection,
        new RealtimeCredentialReference('app_key', $key->id),
        'sub-signature',
        'signaturechannel1234567890123456789012',
        'conn-signature',
    );
    app(RealtimeSubscriptionManager::class)->subscribe($subscription);

    config()->set('broadcasting.default', 'reverb');
    config()->set('broadcasting.connections.reverb.key', 'test-key');
    config()->set('broadcasting.connections.reverb.secret', 'test-secret');
    config()->set('broadcasting.connections.reverb.app_id', 'test-app-id');

    $channel = $subscription->privateChannelName();

    $response = $this->withHeaders([
        'X-Mozia-App-Key' => $key->rawKey,
        'X-Connection-Id' => 'conn-signature',
    ])->postJson("/api/apps/{$app->id}/broadcasting/auth", [
        'socket_id' => '123.456',
        'channel_name' => $channel,
    ])->assertOk();

    // The signature was base64 of the raw HMAC, which no Pusher-protocol server accepts:
    // a private subscription then hangs unsubscribed rather than failing loudly, so
    // every realtime delivery silently stopped at the socket. Caught by the QA-01
    // integration environment against a real Reverb server, because every test until
    // then used the null broadcaster.
    $expected = 'test-key:'.hash_hmac('sha256', "123.456:{$channel}", 'test-secret');

    expect($response->json('auth'))->toBe($expected)
        ->and($response->json('auth'))->toMatch('/^test-key:[0-9a-f]{64}$/');
});

it('refuses channel authorization with 503 when no broadcaster is configured', function (): void {
    [, $app, $collection] = realtimeSecurityApp();
    $key = AppKey::factory()->ofType(AppKeyType::MasterKey)->create(['app_id' => $app->id]);
    $subscription = realtimeSecuritySubscription(
        $app,
        $collection,
        new RealtimeCredentialReference('app_key', $key->id),
        'sub-unconfigured',
        'unconfiguredchannel12345678901234567890',
        'conn-unconfigured',
    );
    app(RealtimeSubscriptionManager::class)->subscribe($subscription);

    // The default install: BROADCAST_CONNECTION=null, which has no secret to sign with.
    // QA-02 measured what a client then sees -- subscribe answers 201 and hands out a
    // channel, and this endpoint is where the deployment's missing broadcaster finally
    // shows up. It must say "not configured", not hand back a signature nothing can
    // verify and leave the client waiting on a socket that will never deliver.
    config()->set('broadcasting.default', 'null');

    $this->withHeaders([
        'X-Mozia-App-Key' => $key->rawKey,
        'X-Connection-Id' => 'conn-unconfigured',
    ])->postJson("/api/apps/{$app->id}/broadcasting/auth", [
        'socket_id' => '123.456',
        'channel_name' => $subscription->privateChannelName(),
    ])->assertStatus(503)->assertJson(['code' => 'SERVICE_UNAVAILABLE']);
});
