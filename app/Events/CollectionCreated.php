<?php

namespace App\Events;

use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;

class CollectionCreated extends MoziaEvent
{
    public function __construct(
        App $app,
        public Collection $collection,
    ) {
        parent::__construct($app);
    }
}
