<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Collections\app\Models\Collection;

/**
 * Manages PostgreSQL list partitions for the records table.
 *
 * Each collection gets its own partition so queries scoped to a single
 * collection_id only scan the relevant subset of rows. On non-PostgreSQL
 * drivers (e.g. SQLite in tests) all operations are graceful no-ops.
 */
class PartitionManager
{
    public function isSupported(): bool
    {
        return DB::getDriverName() === 'pgsql';
    }

    /**
     * Create a partition for a collection.
     *
     * @param  \Illuminate\Database\Connection|null  $connection  Use a separate connection to avoid sharing an aborted transaction (e.g. in tests).
     */
    public function createPartition(Collection $collection, $connection = null): void
    {
        if (! $this->isSupported()) {
            return;
        }

        $db = $connection ?? DB::connection();

        $name = $this->partitionName($collection->id);

        if ($this->partitionExists($name, $db)) {
            return;
        }

        try {
            $db->statement(
                "CREATE TABLE IF NOT EXISTS {$name} PARTITION OF records FOR VALUES IN (?)",
                [$collection->id],
            );
        } catch (\Throwable $e) {
            Log::warning("Failed to create partition {$name}: {$e->getMessage()}");
        }
    }

    /**
     * Drop a partition when a collection is permanently removed.
     */
    public function dropPartition(Collection $collection): void
    {
        if (! $this->isSupported()) {
            return;
        }

        $name = $this->partitionName($collection->id);

        if (! $this->partitionExists($name)) {
            return;
        }

        try {
            DB::statement("DROP TABLE IF EXISTS {$name}");
        } catch (\Throwable $e) {
            Log::warning("Failed to drop partition {$name}: {$e->getMessage()}");
        }
    }

    /**
     * Create a default partition that catches any rows not matched by
     * a collection-specific partition. Required so inserts never fail.
     */
    public function ensureDefaultPartition(): void
    {
        if (! $this->isSupported()) {
            return;
        }

        if ($this->partitionExists('records_default')) {
            return;
        }

        try {
            DB::statement('CREATE TABLE IF NOT EXISTS records_default PARTITION OF records DEFAULT');
        } catch (\Throwable $e) {
            Log::warning("Failed to create default partition: {$e->getMessage()}");
        }
    }

    /**
     * Create partitions for all existing collections that don't have one yet.
     */
    public function syncPartitions(): void
    {
        if (! $this->isSupported()) {
            return;
        }

        $this->ensureDefaultPartition();

        Collection::query()
            ->select('id')
            ->orderBy('id')
            ->chunk(100, function ($collections): void {
                foreach ($collections as $collection) {
                    $this->createPartition($collection);
                }
            });
    }

    public function partitionName(int $collectionId): string
    {
        return "records_collection_{$collectionId}";
    }

    protected function partitionExists(string $name, $connection = null): bool
    {
        $db = $connection ?? DB::connection();

        return $db->table('information_schema.tables')
            ->where('table_schema', 'public')
            ->where('table_name', $name)
            ->exists();
    }
}
