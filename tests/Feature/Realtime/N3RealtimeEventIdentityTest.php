<?php

use App\Events\RecordUpdated;
use App\Jobs\BroadcastRealtimeEventJob;
use App\Models\User;
use App\Realtime\RealtimeCredentialReference;
use App\Realtime\RealtimeEventBroadcaster;
use App\Realtime\RealtimePrincipalResolver;
use App\Realtime\RealtimeRecordEvent;
use App\Realtime\RealtimeSubscription;
use App\Realtime\RealtimeSubscriptionManager;
use App\Support\PrincipalDTO;
use App\Support\Query\QueryDTO;
use App\Support\Security\AppKeyCapabilityRegistry;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Services\RecordService;

/**
 * N3 -- every write is announced once, and two writes in one second are two announcements.
 *
 * RT-DEDUP-01 (examples 38D): Alice edited a shared message and then, in the same second,
 * removed Bob from its ACL. Bob received record.created and record.updated but never
 * record.removed, and Alice received one of her two updates. REST hid the record from Bob
 * correctly. BroadcastRealtimeEventJob suppressed duplicates by `type:record:updated_at`,
 * and updated_at has whole-second precision, so the second write in a second was taken for
 * a replay of the first.
 *
 *   Identity   each RecordCreated/Updated/Deleted mints its own ULID; the job claims that
 *              id once. The same event raised twice, a doubled listener or a redelivered
 *              job is still sent once; two distinct writes are both sent.
 *   Now        a job may run after later writes (or, with several workers, before earlier
 *              ones). A recipient gets the write only if it may read it as written AND as
 *              the record stands now; one shut out since gets record.removed, possibly once
 *              per queued update. A repeated removal is harmless, a lost one is not.
 *   Retry      a job that fails before sending to anyone releases its claim and is retried
 *              in full; one that fails part-way sends nothing more (at most once).
 */
function n3Session(App $app, AppUser $user): AppSession
{
    return AppSession::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $user->id,
        'token_hash' => AppSession::hashToken('n3-'.Str::random(24)),
        'expires_at' => now()->addHour(),
    ]);
}

function n3Subscribe(App $app, Collection $collection, AppSession $session, string $name): void
{
    app(RealtimeSubscriptionManager::class)->subscribe(new RealtimeSubscription(
        id: "sub-n3-{$name}",
        appId: $app->id,
        collectionId: $collection->id,
        connectionId: "conn-n3-{$name}",
        channelToken: str_pad("n3channel{$name}", 40, 'x'),
        queryDto: new QueryDTO,
        credential: new RealtimeCredentialReference(RealtimeCredentialReference::APP_SESSION, $session->id),
        createdAt: now()->toISOString(),
    ));
}

/**
 * A conversation message Alice created and shared with Bob; both are subscribed to the
 * collection with their own sessions.
 *
 * @return array{app: App, collection: Collection, alice: AppUser, bob: AppUser, record: Record}
 */
function n3Conversation(): array
{
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);
    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'messages',
        'schema' => null,
        'app_user_permissions' => ['read' => true],
    ]);

    $alice = AppUser::factory()->create(['app_id' => $app->id]);
    $bob = AppUser::factory()->create(['app_id' => $app->id]);
    n3Subscribe($app, $collection, n3Session($app, $alice), 'alice');
    n3Subscribe($app, $collection, n3Session($app, $bob), 'bob');

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['body' => 'hello', 'secret' => 'shared'],
        'acl' => [
            'read' => ['app_users' => [$alice->id, $bob->id]],
            'write' => ['app_users' => [$alice->id]],
        ],
        'created_by' => $alice->id,
    ]);

    return compact('app', 'collection', 'alice', 'bob', 'record');
}

/** Event types each subscriber received, in order: ['alice' => [...], 'bob' => [...]]. */
function n3Received(): array
{
    $received = ['alice' => [], 'bob' => []];

    foreach (Event::dispatched(RealtimeRecordEvent::class) as [$event]) {
        $received[substr($event->subscriptionId, strlen('sub-n3-'))][] = $event->payload['type'];
    }

    return $received;
}

/** @return array<int, array<string, mixed>> the payloads one subscriber received */
function n3Payloads(string $name): array
{
    return collect(Event::dispatched(RealtimeRecordEvent::class))
        ->map(fn (array $dispatch): RealtimeRecordEvent => $dispatch[0])
        ->filter(fn (RealtimeRecordEvent $event): bool => $event->subscriptionId === "sub-n3-{$name}")
        ->map(fn (RealtimeRecordEvent $event): array => $event->payload)
        ->values()
        ->all();
}

function n3RemoveBob(array $c, Record $record): Record
{
    return app(RecordService::class)->update($record, [
        'acl' => [
            'read' => ['app_users' => [$c['alice']->id]],
            'write' => ['app_users' => [$c['alice']->id]],
        ],
    ], app: $c['app'], collection: $c['collection']);
}

function n3Edit(array $c, Record $record, string $body): Record
{
    return app(RecordService::class)->update($record, ['data' => ['body' => $body]], app: $c['app'], collection: $c['collection']);
}

function n3Handle(BroadcastRealtimeEventJob $job): void
{
    app()->call([$job, 'handle']);
}

/** The job as the queue would hand it out again: a fresh copy of the same payload. */
function n3Redelivered(BroadcastRealtimeEventJob $job): BroadcastRealtimeEventJob
{
    return unserialize(serialize($job));
}

/**
 * A principal resolver that throws on its Nth call -- a database that goes away part-way
 * through a fan-out.
 */
function n3FailingResolver(int $failOnCall): RealtimePrincipalResolver
{
    $resolver = new class(app(AppKeyCapabilityRegistry::class)) extends RealtimePrincipalResolver
    {
        public int $calls = 0;

        public int $failOnCall = 0;

        public function resolve(RealtimeSubscription $subscription): ?PrincipalDTO
        {
            $this->calls++;

            if ($this->calls === $this->failOnCall) {
                throw new RuntimeException('SQLSTATE[08006]: connection lost');
            }

            return parent::resolve($subscription);
        }
    };
    $resolver->failOnCall = $failOnCall;
    app()->instance(RealtimePrincipalResolver::class, $resolver);

    return $resolver;
}

beforeEach(function (): void {
    enableRealtimeTransport();
    Event::fake([RealtimeRecordEvent::class]);
});

/*
|--------------------------------------------------------------------------
| Distinct writes are distinct events
|--------------------------------------------------------------------------
*/

it('announces two updates in the same second, and tells the member the second one removed', function (): void {
    $c = n3Conversation();
    $this->freezeSecond();

    $first = n3Edit($c, $c['record'], 'edited');
    $second = n3RemoveBob($c, $first);

    // The condition RT-DEDUP-01 needed: both writes carry the same whole-second updated_at.
    expect($second->updated_at->toISOString())->toBe($first->updated_at->toISOString());

    expect(n3Received())->toBe([
        'alice' => ['record.updated', 'record.updated'],
        'bob' => ['record.updated', 'record.removed'],
    ]);
    expect(n3Payloads('bob')[1]['record'])->toBe(['id' => $c['record']->id]);
});

it('sends record.removed when an ACL change hides the record from a subscriber', function (): void {
    $c = n3Conversation();

    n3RemoveBob($c, $c['record']);

    expect(n3Received())->toBe([
        'alice' => ['record.updated'],
        'bob' => ['record.removed'],
    ]);
});

it('leaves create and delete unaffected, even within one second', function (): void {
    $c = n3Conversation();
    $this->freezeSecond();
    $service = app(RecordService::class);

    $record = $service->create($c['app'], $c['collection'], [
        'data' => ['body' => 'new'],
        'acl' => [
            'read' => ['app_users' => [$c['alice']->id, $c['bob']->id]],
            'write' => ['app_users' => [$c['alice']->id]],
        ],
    ]);
    $record = n3Edit($c, $record, 'changed');
    $service->delete($record);

    expect(n3Received())->toBe([
        'alice' => ['record.created', 'record.updated', 'record.deleted'],
        'bob' => ['record.created', 'record.updated', 'record.deleted'],
    ]);
});

it('mints one identity per event and carries it to the queued job', function (): void {
    $c = n3Conversation();
    Queue::fake([BroadcastRealtimeEventJob::class]);

    $one = new RecordUpdated($c['app'], $c['record']);
    $two = new RecordUpdated($c['app'], $c['record']);
    app(RealtimeEventBroadcaster::class)->handle($one);

    expect($one->eventId)->not->toBe($two->eventId)
        ->and(Str::isUlid($one->eventId))->toBeTrue()
        // The same event restored from a queued listener keeps its identity.
        ->and(unserialize(serialize($one))->eventId)->toBe($one->eventId);

    Queue::assertPushed(BroadcastRealtimeEventJob::class, function (BroadcastRealtimeEventJob $job) use ($one, $c): bool {
        return $job->eventId === $one->eventId
            && $job->recordSnapshot['created_by'] === $c['alice']->id;
    });
});

/*
|--------------------------------------------------------------------------
| A repeat of the same event is still one event
|--------------------------------------------------------------------------
*/

it('delivers a domain event raised twice only once', function (): void {
    $c = n3Conversation();
    $event = new RecordUpdated($c['app'], $c['record']);

    event($event);
    event($event);

    expect(n3Received())->toBe([
        'alice' => ['record.updated'],
        'bob' => ['record.updated'],
    ]);
});

it('delivers once when the broadcaster is registered twice', function (): void {
    $c = n3Conversation();
    Event::listen(RecordUpdated::class, RealtimeEventBroadcaster::class);

    event(new RecordUpdated($c['app'], $c['record']));

    expect(n3Received())->toBe([
        'alice' => ['record.updated'],
        'bob' => ['record.updated'],
    ]);
});

it('does not deliver a redelivered job a second time', function (): void {
    $c = n3Conversation();
    Queue::fake([BroadcastRealtimeEventJob::class]);
    n3Edit($c, $c['record'], 'edited');
    $job = Queue::pushed(BroadcastRealtimeEventJob::class)->sole();

    n3Handle($job);
    n3Handle(n3Redelivered($job));

    expect(n3Received())->toBe([
        'alice' => ['record.updated'],
        'bob' => ['record.updated'],
    ]);
});

it('still suppresses a redelivery that arrives long after the old five-second window', function (): void {
    $c = n3Conversation();
    Queue::fake([BroadcastRealtimeEventJob::class]);
    n3Edit($c, $c['record'], 'edited');
    $job = Queue::pushed(BroadcastRealtimeEventJob::class)->sole();

    expect(config('mozia.realtime.event_dedup_ttl'))->toBeGreaterThanOrEqual(90 + 5 + 10 + 15);

    n3Handle($job);
    // Past the old 5 s window and the first backoffs, and as late as the database queue's
    // retry_after (90 s) hands out a job whose worker died. Within 120 s, so the
    // subscriptions themselves have not expired from the registry.
    $this->travel(95)->seconds();
    n3Handle(n3Redelivered($job));

    expect(n3Received())->toBe([
        'alice' => ['record.updated'],
        'bob' => ['record.updated'],
    ]);
});

it('sends a redelivered job again once its claim has expired', function (): void {
    $c = n3Conversation();
    // A short window so the subscriptions (120 s in the registry) outlive it.
    config(['mozia.realtime.event_dedup_ttl' => 30]);
    Queue::fake([BroadcastRealtimeEventJob::class]);
    n3Edit($c, $c['record'], 'edited');
    $job = Queue::pushed(BroadcastRealtimeEventJob::class)->sole();

    n3Handle($job);
    $this->travel(31)->seconds();
    n3Handle(n3Redelivered($job));

    // Documented: at most once within the window, a repeat after it.
    expect(n3Received())->toBe([
        'alice' => ['record.updated', 'record.updated'],
        'bob' => ['record.updated', 'record.updated'],
    ]);
});

it('retries in full a job that failed before sending to anyone', function (): void {
    $c = n3Conversation();
    Queue::fake([BroadcastRealtimeEventJob::class]);
    n3Edit($c, $c['record'], 'edited');
    $job = Queue::pushed(BroadcastRealtimeEventJob::class)->sole();
    n3FailingResolver(failOnCall: 1);

    expect(fn () => n3Handle($job))->toThrow(RuntimeException::class)
        ->and(n3Received())->toBe(['alice' => [], 'bob' => []]);

    // The queue's retry: the claim was given back, so the event goes out once.
    n3Handle(n3Redelivered($job));
    n3Handle(n3Redelivered($job));

    expect(n3Received())->toBe([
        'alice' => ['record.updated'],
        'bob' => ['record.updated'],
    ]);
});

it('sends nothing more for a job that failed part-way, rather than repeating what it sent', function (): void {
    $c = n3Conversation();
    Queue::fake([BroadcastRealtimeEventJob::class]);
    n3Edit($c, $c['record'], 'edited');
    $job = Queue::pushed(BroadcastRealtimeEventJob::class)->sole();
    n3FailingResolver(failOnCall: 2);
    Log::spy();

    // Ends normally: no retry is scheduled for an event some recipients already have.
    n3Handle($job);
    n3Handle(n3Redelivered($job));

    $received = n3Received();
    expect(count($received['alice']) + count($received['bob']))->toBe(1);
    Log::shouldHaveReceived('warning')->with('Realtime fan-out interrupted; event dropped for the remaining recipients.', Mockery::on(
        fn (array $context): bool => $context['sent'] === 1 && $context['exception'] === RuntimeException::class,
    ))->once();
});

/*
|--------------------------------------------------------------------------
| Jobs that run after later writes
|--------------------------------------------------------------------------
*/

it('never hands a removed member the content of an earlier queued update', function (bool $reversed): void {
    $c = n3Conversation();
    Queue::fake([BroadcastRealtimeEventJob::class]);
    $this->freezeSecond();

    n3RemoveBob($c, n3Edit($c, $c['record'], 'edited after Bob left'));
    $jobs = Queue::pushed(BroadcastRealtimeEventJob::class)->values();
    expect($jobs)->toHaveCount(2);

    // Both jobs run once both writes are committed -- in queue order, or the other way
    // round when two workers take them.
    foreach ($reversed ? $jobs->reverse() : $jobs as $job) {
        n3Handle($job);
    }

    // Each queued update tells Bob the record is gone; neither shows him the edit.
    expect(n3Received())->toBe([
        'alice' => ['record.updated', 'record.updated'],
        'bob' => ['record.removed', 'record.removed'],
    ]);
    foreach (n3Payloads('bob') as $payload) {
        expect($payload['record'])->toBe(['id' => $c['record']->id]);
    }
})->with(['in queue order' => [false], 'out of order' => [true]]);

it('keeps a field hidden that a later write hid from the recipient', function (): void {
    $c = n3Conversation();
    Queue::fake([BroadcastRealtimeEventJob::class]);

    $record = n3Edit($c, $c['record'], 'edited');
    app(RecordService::class)->update($record, ['acl' => [
        'read' => ['app_users' => [$c['alice']->id, $c['bob']->id]],
        'write' => ['app_users' => [$c['alice']->id]],
        'field_access' => ['hidden_fields' => ['app_users' => [(string) $c['bob']->id => ['secret']]]],
    ]], app: $c['app'], collection: $c['collection']);

    n3Handle(Queue::pushed(BroadcastRealtimeEventJob::class)->first());

    expect(n3Payloads('bob')[0]['record']['data'])->toBe(['body' => 'edited'])
        ->and(n3Payloads('alice')[0]['record']['data'])->toBe(['body' => 'edited', 'secret' => 'shared']);
});

it('admits the record creator the way REST does', function (): void {
    $c = n3Conversation();
    // Shared with Bob only; Alice reads it as its creator (Record::canPrincipalRead).
    $c['record']->update(['acl' => ['read' => ['app_users' => [$c['bob']->id]]]]);

    n3Edit($c, $c['record']->fresh(), 'edited');

    expect(n3Received())->toBe([
        'alice' => ['record.updated'],
        'bob' => ['record.updated'],
    ]);
});

/*
|--------------------------------------------------------------------------
| Jobs without an event identity
|--------------------------------------------------------------------------
*/

it('tells apart two jobs without an identity that differ in content but not in second', function (): void {
    $c = n3Conversation();
    $snapshot = fn (string $body): array => [
        'id' => $c['record']->id,
        'collection_id' => $c['collection']->id,
        'data' => ['body' => $body, 'secret' => 'shared'],
        'acl' => $c['record']->acl,
        'created_at' => '2026-11-28T10:00:00.000000Z',
        'updated_at' => '2026-11-28T10:00:05.000000Z',
    ];

    // As queued before the upgrade: no event identity.
    n3Handle(new BroadcastRealtimeEventJob($c['app']->id, $c['collection']->id, 'record.updated', $snapshot('one')));
    n3Handle(new BroadcastRealtimeEventJob($c['app']->id, $c['collection']->id, 'record.updated', $snapshot('two')));
    n3Handle(new BroadcastRealtimeEventJob($c['app']->id, $c['collection']->id, 'record.updated', $snapshot('two')));

    expect(n3Received())->toBe([
        'alice' => ['record.updated', 'record.updated'],
        'bob' => ['record.updated', 'record.updated'],
    ]);
});

it('still delivers when the de-duplication window is configured as zero', function (): void {
    $c = n3Conversation();
    config(['mozia.realtime.event_dedup_ttl' => 0]);

    n3Edit($c, $c['record'], 'edited');

    expect(n3Received())->toBe([
        'alice' => ['record.updated'],
        'bob' => ['record.updated'],
    ]);
});
