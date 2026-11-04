<?php

namespace App\Listeners;

use App\Events\RecordCreated;
use App\Events\RecordDeleted;
use App\Events\RecordUpdated;
use App\Support\Query\QueryCache;

class InvalidateRecordCache
{
    public function __construct(
        protected QueryCache $cache,
    ) {}

    public function handle(RecordCreated|RecordUpdated|RecordDeleted $event): void
    {
        $this->cache->invalidateCollection(
            $event->app->id,
            $event->record->collection_id,
        );
    }
}
