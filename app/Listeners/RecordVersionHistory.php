<?php

namespace App\Listeners;

use App\Events\RecordCreated;
use App\Events\RecordDeleted;
use App\Events\RecordUpdated;
use App\Models\RecordVersion;
use Illuminate\Contracts\Queue\ShouldQueue;

class RecordVersionHistory implements ShouldQueue
{
    public int $tries = 3;

    public int $backoff = 5;

    public function handle(RecordCreated|RecordUpdated|RecordDeleted $event): void
    {
        $record = $event->record;

        $operation = match (true) {
            $event instanceof RecordCreated => 'created',
            $event instanceof RecordUpdated => 'updated',
            $event instanceof RecordDeleted => 'deleted',
        };

        RecordVersion::create([
            'record_id' => $record->id,
            'collection_id' => $record->collection_id,
            'app_id' => $event->app->id,
            'data' => $operation === 'deleted' ? null : $record->data,
            'operation' => $operation,
            'actor_id' => $record->created_by ?? null,
            'created_at' => now(),
        ]);
    }
}
