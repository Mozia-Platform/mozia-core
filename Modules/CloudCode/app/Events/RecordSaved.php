<?php

namespace Modules\CloudCode\app\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\Records\app\Models\Record;

class RecordSaved
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public Record $record,
        public string $action,
    ) {}
}
