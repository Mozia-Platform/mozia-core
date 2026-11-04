<?php

namespace App\Events;

use Modules\Apps\app\Models\App;
use Modules\Records\app\Models\Record;

class RecordDeleted extends MoziaEvent
{
    public function __construct(
        App $app,
        public Record $record,
    ) {
        parent::__construct($app);
    }
}
