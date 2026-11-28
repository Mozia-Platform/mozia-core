<?php

namespace App\Events;

use Illuminate\Support\Str;
use Modules\Apps\app\Models\App;
use Modules\Records\app\Models\Record;

class RecordUpdated extends MoziaEvent
{
    /**
     * N3: one identity per write, minted once when the write is announced. Realtime carries
     * it to the queued broadcast job and suppresses a second delivery of the same id, so a
     * duplicated dispatch of this event or a retried job is not sent twice, while two
     * distinct writes -- even in the same second -- are each delivered. Set once here; not
     * readonly only so SerializesModels can restore it when a queued listener runs.
     */
    public string $eventId;

    public function __construct(
        App $app,
        public Record $record,
        public array $previousRecordSnapshot = [],
    ) {
        parent::__construct($app);

        $this->eventId = (string) Str::ulid();
    }
}
