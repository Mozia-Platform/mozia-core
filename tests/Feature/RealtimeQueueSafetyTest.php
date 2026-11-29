<?php

use App\Jobs\BroadcastRealtimeEventJob;
use App\Models\User;
use App\Realtime\RealtimeCredentialReference;
use App\Realtime\RealtimeRecordEvent;
use App\Realtime\RealtimeSubscription;
use App\Realtime\RealtimeSubscriptionManager;
use App\Support\Query\QueryDTO;
use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Services\RecordService;

/**
 * REL-09B -- one queue hop, nothing left behind when the transport is down, nothing sent
 * for a write that did not commit.
 *
 * REL-09's two-client run found that RealtimeRecordEvent was a ShouldBroadcast: the
 * realtime job, already on the `realtime` queue, queued a second job per recipient on the
 * DEFAULT queue to make the HTTP call to Reverb. With Reverb down those failed into
 * failed_jobs (6 for 3 writes x 2 subscribers), and the job's own catch-and-log never ran
 * because the exception happened later, in another job.
 *
 *   One hop    the realtime job sends to the transport itself (ShouldBroadcastNow). It is
 *              still queued: nothing in the request waits on Reverb.
 *   Outage     a connection failure is logged once, the remaining recipients of that event
 *              are skipped, and the job completes -- no retry, no failed job. Delivery was
 *              never promised (Beta). A failure that is about one payload, not the
 *              transport, does not stop the others.
 *   Commit     the job is queued after the surrounding transaction commits, so a write that
 *              rolls back is never announced.
 */
function rqsFakeBroadcaster(): object
{
    $fake = new class extends Broadcaster
    {
        /** @var array<int, array{channel: string, event: string, payload: array}> */
        public array $sent = [];

        public int $attempts = 0;

        public ?string $failWith = null;

        public function auth($request)
        {
            return null;
        }

        public function validAuthenticationResponse($request, $result)
        {
            return null;
        }

        public function broadcast(array $channels, $event, array $payload = [])
        {
            $this->attempts++;

            if ($this->failWith !== null) {
                throw new BroadcastException($this->failWith);
            }

            foreach ($channels as $channel) {
                $this->sent[] = ['channel' => (string) $channel, 'event' => $event, 'payload' => $payload];
            }
        }
    };

    Broadcast::extend('rel09b-fake', fn () => $fake);
    config([
        'broadcasting.default' => 'rel09b',
        'broadcasting.connections.rel09b' => ['driver' => 'rel09b-fake', 'key' => 'k', 'secret' => 's', 'app_id' => 'a'],
    ]);

    return $fake;
}

/** An app, a collection and two live subscriptions for its owner, on two connections. */
function rqsApp(): array
{
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);
    $collection = Collection::factory()->create(['app_id' => $app->id, 'name' => 'notes', 'schema' => null]);

    foreach (['a', 'b'] as $n) {
        app(RealtimeSubscriptionManager::class)->subscribe(new RealtimeSubscription(
            id: "sub_{$n}",
            appId: $app->id,
            collectionId: $collection->id,
            connectionId: "conn_{$n}",
            channelToken: RealtimeSubscriptionManager::generateChannelToken(),
            queryDto: new QueryDTO,
            credential: new RealtimeCredentialReference(RealtimeCredentialReference::DASHBOARD_USER, $owner->id),
            createdAt: now()->toISOString(),
        ));
    }

    return [$owner, $app, $collection];
}

function rqsJob(App $app, Collection $collection, int $id = 1): BroadcastRealtimeEventJob
{
    return new BroadcastRealtimeEventJob($app->id, $collection->id, 'record.created', [
        'id' => $id,
        'collection_id' => $collection->id,
        'data' => ['title' => "r{$id}"],
        'acl' => ['read' => ['public' => true]],
        'created_at' => now()->toISOString(),
        'updated_at' => now()->toISOString(),
    ]);
}

it('is sent by the realtime job itself, not queued again', function (): void {
    expect(is_subclass_of(RealtimeRecordEvent::class, ShouldBroadcastNow::class))->toBeTrue();

    $fake = rqsFakeBroadcaster();
    [, $app, $collection] = rqsApp();
    Queue::fake();

    app()->call([rqsJob($app, $collection), 'handle']);

    Queue::assertNothingPushed();
    // Read as the transport sends it: broadcastWith() hands record.data over as a
    // JsonSerializable object (Stage 2 G1), which the broadcaster encodes, so the payload
    // is plucked from its JSON round trip, not from the objects before encoding.
    $sent = json_decode((string) json_encode($fake->sent), true);

    expect($fake->sent)->toHaveCount(2)
        ->and(collect($sent)->pluck('payload.record.data.title')->all())->toBe(['r1', 'r1'])
        // One event per subscriber, each on its own channel.
        ->and(collect($fake->sent)->pluck('channel')->unique())->toHaveCount(2);
});

it('leaves no queued or failed job behind when the transport is unreachable', function (): void {
    $fake = rqsFakeBroadcaster();
    $fake->failWith = 'Pusher error: cURL error 7: Failed to connect to 127.0.0.1 port 18081 after 0 ms: Could not connect to server.';
    [, $app, $collection] = rqsApp();
    config(['queue.default' => 'database', 'queue.realtime_connection' => 'database']);

    foreach ([1, 2, 3] as $id) {
        dispatch(rqsJob($app, $collection, $id));
    }

    // --memory: the worker runs in the test process, which is past the 128 MB default in a
    // full suite run, and a worker over its limit stops after one job.
    Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'realtime,default', '--stop-when-empty' => true, '--tries' => 1, '--memory' => 4096]);

    expect(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        // One attempt per event: the second subscriber of each is skipped, not tried.
        ->and($fake->attempts)->toBe(3);
});

it('logs a transport outage once per event and skips the rest of its recipients', function (): void {
    $fake = rqsFakeBroadcaster();
    $fake->failWith = 'Pusher error: cURL error 28: Operation timed out after 30001 milliseconds.';
    [, $app, $collection] = rqsApp();
    Log::spy();

    app()->call([rqsJob($app, $collection), 'handle']);

    expect($fake->attempts)->toBe(1);
    Log::shouldHaveReceived('warning')->with('Realtime transport unreachable; event dropped.', Mockery::on(
        fn (array $context): bool => $context['skipped_recipients'] === 1 && ! array_key_exists('message', $context),
    ))->once();
});

it('still tries the other recipients when one delivery fails for its own reason', function (): void {
    $fake = rqsFakeBroadcaster();
    $fake->failWith = 'Pusher error: Payload too large.';
    [, $app, $collection] = rqsApp();

    app()->call([rqsJob($app, $collection), 'handle']);

    expect($fake->attempts)->toBe(2);
});

it('announces nothing for a write whose transaction rolls back', function (): void {
    rqsFakeBroadcaster();
    [, $app, $collection] = rqsApp();
    Queue::fake();

    try {
        DB::transaction(function () use ($app, $collection): void {
            app(RecordService::class)->create($app, $collection, ['data' => ['title' => 'never']]);

            throw new RuntimeException('roll back');
        });
    } catch (RuntimeException) {
    }

    Queue::assertNotPushed(BroadcastRealtimeEventJob::class);

    DB::transaction(fn () => app(RecordService::class)->create($app, $collection, ['data' => ['title' => 'kept']]));

    Queue::assertPushed(BroadcastRealtimeEventJob::class, 1);
});
