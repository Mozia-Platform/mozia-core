<?php

namespace App\Listeners;

use App\Events\CollectionCreated;
use App\Support\Database\PartitionManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CreateCollectionPartition implements ShouldQueue
{
    public int $tries = 3;

    public int $backoff = 10;

    public function __construct(
        protected PartitionManager $partitionManager,
    ) {}

    public function handle(CollectionCreated $event): void
    {
        if (! $this->partitionManager->isSupported()) {
            return;
        }

        try {
            $connection = config('database.default') === 'pgsql'
                ? DB::connection('pgsql_partition')
                : null;
            $this->partitionManager->createPartition($event->collection, $connection);
        } catch (\Throwable $e) {
            Log::warning("Failed to create partition for collection {$event->collection->id}: {$e->getMessage()}");
        }
    }
}
