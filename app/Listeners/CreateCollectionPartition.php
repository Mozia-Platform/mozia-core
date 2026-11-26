<?php

namespace App\Listeners;

use App\Events\CollectionCreated;
use App\Support\Database\PartitionManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;

class CreateCollectionPartition implements ShouldQueue
{
    use InteractsWithQueue;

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

        // The DDL runs on the default connection inside its own savepoint: a separate
        // connection waited forever on locks the dispatching transaction still held when
        // the queue runs synchronously. A failure is logged by the manager; queued, the
        // job is released to try again after the backoff, and the deployment check
        // reports any collection still without its partition.
        if ($this->partitionManager->createPartition($event->collection) === 'failed'
            && $this->job !== null && $this->attempts() < $this->tries) {
            $this->release($this->backoff);
        }
    }
}
