<?php

namespace App\Realtime;

use App\Events\RecordCreated;
use App\Events\RecordDeleted;
use App\Events\RecordUpdated;
use App\Jobs\BroadcastRealtimeEventJob;
use App\Support\Realtime\RealtimeAvailability;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Listens for record events and dispatches queued broadcast job.
 *
 * Decouples broadcasting from the request lifecycle for better API response times.
 * The actual broadcast logic runs in BroadcastRealtimeEventJob (redis queue, 3 retries, 5-15s backoff).
 */
class RealtimeEventBroadcaster
{
    public function __construct(
        protected RealtimeAvailability $availability,
    ) {}

    /**
     * REL-06: realtime is optional, the write is not. The event is raised after the record
     * has committed, so a throw here turned a saved record into a 500 -- and a client
     * retrying it into a duplicate. With no transport there is nobody to deliver to, so
     * nothing is queued; when the realtime queue refuses the job, the event is dropped and
     * logged (realtime never promised delivery) and the write still succeeds.
     */
    public function handle(RecordCreated|RecordUpdated|RecordDeleted $event): void
    {
        if (! $this->availability->isAvailable()) {
            return;
        }

        $record = $event->record;
        $app = $event->app;

        $eventType = match (true) {
            $event instanceof RecordCreated => 'record.created',
            $event instanceof RecordUpdated => 'record.updated',
            $event instanceof RecordDeleted => 'record.deleted',
        };

        // created_by travels with the snapshot because the creator is admitted by it, not
        // by the ACL (Record::canPrincipalRead): without it the job judged a record the
        // creator can read over REST as unreadable to that creator.
        $snapshot = [
            'id' => $record->id,
            'collection_id' => $record->collection_id,
            'data' => $record->data ?? [],
            'acl' => $record->acl ?? [],
            'created_by' => $record->created_by,
            'created_at' => $record->created_at?->toISOString(),
            'updated_at' => $record->updated_at?->toISOString(),
        ];

        $previousRecordSnapshot = $event instanceof RecordUpdated && $event->previousRecordSnapshot !== []
            ? $event->previousRecordSnapshot
            : null;

        // REL-09B: queued once the surrounding transaction commits -- immediately when there
        // is none, never when it rolls back -- so a write that did not happen is never
        // announced. The try sits inside the callback: a queue that refuses the job at
        // commit time must not turn a committed write into an error either.
        // N3: the event's own identity, not the record's timestamp, names this write for
        // de-duplication. updated_at has whole-second precision, so two writes in one
        // second shared a key and the second was dropped -- with it any record.removed it
        // owed a subscriber it had just shut out.
        $eventId = $event->eventId;

        DB::afterCommit(function () use ($app, $record, $eventType, $snapshot, $previousRecordSnapshot, $eventId): void {
            try {
                BroadcastRealtimeEventJob::dispatch(
                    $app->id,
                    $record->collection_id,
                    $eventType,
                    $snapshot,
                    $previousRecordSnapshot,
                    $eventId,
                );
            } catch (Throwable $exception) {
                Log::warning('Realtime event not queued; the record write is unaffected.', [
                    'app_id' => $app->id,
                    'collection_id' => $record->collection_id,
                    'event' => $eventType,
                    'exception' => $exception::class,
                ]);
            }
        });
    }
}
