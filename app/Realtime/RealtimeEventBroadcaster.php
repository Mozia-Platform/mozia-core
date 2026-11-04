<?php

namespace App\Realtime;

use App\Events\RecordCreated;
use App\Events\RecordDeleted;
use App\Events\RecordUpdated;
use App\Jobs\BroadcastRealtimeEventJob;

/**
 * Listens for record events and dispatches queued broadcast job.
 *
 * Decouples broadcasting from the request lifecycle for better API response times.
 * The actual broadcast logic runs in BroadcastRealtimeEventJob (redis queue, 3 retries, 5-15s backoff).
 */
class RealtimeEventBroadcaster
{
    public function handle(RecordCreated|RecordUpdated|RecordDeleted $event): void
    {
        $record = $event->record;
        $app = $event->app;

        $eventType = match (true) {
            $event instanceof RecordCreated => 'record.created',
            $event instanceof RecordUpdated => 'record.updated',
            $event instanceof RecordDeleted => 'record.deleted',
        };

        $snapshot = [
            'id' => $record->id,
            'collection_id' => $record->collection_id,
            'data' => $record->data ?? [],
            'acl' => $record->acl ?? [],
            'created_at' => $record->created_at?->toISOString(),
            'updated_at' => $record->updated_at?->toISOString(),
        ];

        $previousRecordSnapshot = $event instanceof RecordUpdated && $event->previousRecordSnapshot !== []
            ? $event->previousRecordSnapshot
            : null;

        BroadcastRealtimeEventJob::dispatch(
            $app->id,
            $record->collection_id,
            $eventType,
            $snapshot,
            $previousRecordSnapshot,
        );
    }
}
