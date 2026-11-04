<?php

namespace Modules\CloudCode\app\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\Records\app\Models\Record;

class RecordSaving
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public Record $record,
        public string $action,
    ) {}
}
