<?php

namespace Modules\CloudCode\app\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;
use Modules\CloudCode\app\Events\RecordSaved;

class AfterRecordSaved implements ShouldQueue
{
    public function handle(RecordSaved $event): void
    {
        Log::info('CloudCode: AfterSave triggered', [
            'record_id' => $event->record->id,
            'collection_id' => $event->record->collection_id,
            'action' => $event->action,
        ]);

        // Extend with custom CloudCode logic per-app:
        // - Send notifications
        // - Trigger webhooks
        // - Update aggregates
        // - Broadcast via LiveQuery
    }
}
