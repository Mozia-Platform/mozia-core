<?php

namespace Modules\CloudCode\app\Listeners;

use Illuminate\Support\Facades\Log;
use Modules\CloudCode\app\Events\RecordSaving;

class BeforeRecordSaving
{
    public function handle(RecordSaving $event): void
    {
        Log::info('CloudCode: BeforeSave triggered', [
            'record_id' => $event->record->id,
            'collection_id' => $event->record->collection_id,
            'action' => $event->action,
        ]);

        // Extend with custom CloudCode logic per-app:
        // - Validate data
        // - Transform data
        // - Set defaults
        // - Reject save by throwing exception
    }
}
