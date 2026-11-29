<?php

namespace App\Support\Database;

use App\Support\Database\Dialect\DialectResolver;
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
    /**
     * D7: PostgreSQL only. On the MySQL family InnoDB partitioned tables cannot carry the
     * foreign keys that are the integrity guarantee, so records stay unpartitioned there.
     */
    public function isSupported(): bool
    {
        return app(DialectResolver::class)->for(DB::connection())->capabilities()->partitioning;
    }

    /**
     * Seconds the partition DDL may wait for its lock on `records`, and may run in total.
     * CREATE TABLE ... PARTITION OF takes an ACCESS EXCLUSIVE lock on the parent and checks
     * records_default; bounded, a busy table costs a retry instead of stalling record traffic.
     */
    protected const LOCK_TIMEOUT = '3s';

    protected const STATEMENT_TIMEOUT = '15s';

    /**
     * Create a partition for a collection.
     *
     * PostgreSQL cannot bind parameters in DDL (a bound `FOR VALUES IN (?)` failed every
     * time with 42P18 "could not determine data type of parameter $1"), so the collection
     * id is inlined as an integer. A collection whose rows already sit in records_default
     * is skipped: attaching its partition would fail on those rows, and moving them is a
     * data migration this method never performs. The DDL runs in its own savepoint on the
     * caller's connection, so a failure never aborts the caller's transaction, and with
     * lock and statement timeouts. Failures are logged as errors and reported as 'failed'.
     *
     * @param  \Illuminate\Database\Connection|null  $connection  The connection to use (default connection when null).
     * @return string 'created', 'exists', 'skipped' (rows in records_default), 'failed' or 'unsupported'
     */
    public function createPartition(Collection $collection, $connection = null): string
    {
        if (! $this->isSupported()) {
            return 'unsupported';
        }

        $db = $connection ?? DB::connection();

        $id = (int) $collection->id;
        $name = $this->partitionName($id);

        if ($this->partitionExists($name, $db)) {
            return 'exists';
        }

        if ($this->partitionExists('records_default', $db) && $db->table('records_default')->where('collection_id', $id)->exists()) {
            Log::error("Partition {$name} not created: records of collection {$id} are already in records_default. They stay there and remain readable; giving the collection its own partition needs a data migration.");

            return 'skipped';
        }

        try {
            $db->transaction(function () use ($db, $name, $id): void {
                $db->statement("SET LOCAL lock_timeout = '".self::LOCK_TIMEOUT."'");
                $db->statement("SET LOCAL statement_timeout = '".self::STATEMENT_TIMEOUT."'");
                $db->statement("CREATE TABLE IF NOT EXISTS {$name} PARTITION OF records FOR VALUES IN ({$id})");
            });
        } catch (\Throwable $e) {
            Log::error("Failed to create partition {$name}: {$e->getMessage()}");

            return 'failed';
        }

        return 'created';
    }

    /**
     * Collections that have no partition of their own, so their rows live in
     * records_default. Counts only.
     *
     * @return int|null null when partitioning does not apply (not PostgreSQL)
     */
    public function collectionsWithoutPartition(): ?int
    {
        if (! $this->isSupported()) {
            return null;
        }

        return (int) DB::scalar(
            "SELECT count(*) FROM collections c
              WHERE NOT EXISTS (
                    SELECT 1 FROM pg_inherits i JOIN pg_class p ON p.oid = i.inhrelid
                     WHERE i.inhparent = 'records'::regclass
                       AND p.relname = 'records_collection_' || c.id)"
        );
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
