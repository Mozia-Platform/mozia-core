<?php

namespace App\Events;

use Modules\Apps\app\Models\App;
use Modules\Records\app\Models\Record;

class RecordUpdated extends MoziaEvent
{
    public function __construct(
        App $app,
        public Record $record,
        public array $previousRecordSnapshot = [],
    ) {
        parent::__construct($app);
    }
}
