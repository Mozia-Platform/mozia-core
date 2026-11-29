<?php

use App\Support\Database\SchemaIndexManager;
use Illuminate\Database\Migrations\Migration;
use Modules\Collections\app\Models\Collection;

/**
 * [PG-CHANGE D4] (PGC-6, Q5) -- rebuild `indexed: true` text field indexes for the D4 sort.
 *
 * Record sort and string comparison are byte order in 1.2.0 (COLLATE "C" on PostgreSQL).
 * A text field index built before it is in the database collation on `data->>'f'`, which
 * the new sort key does not use, so it serves nothing. SchemaIndexManager now builds text
 * indexes on the sort key under a new name (`idx_records_c<id>t_...`); syncing every
 * collection drops each old-named text index and creates its replacement. Numeric, boolean
 * and date indexes keep their names and are left alone, except those whose field name is not
 * its own slug or whose name passed 63 bytes (R2-F1b): they move to a hashed name once, and
 * stop being dropped and recreated on every sync.
 *
 * Operator-visible DDL on upgrade: one CREATE INDEX per indexed text field, which blocks
 * writes to `records` while it builds. Record data is not touched. A failed CREATE is
 * logged and skipped by SchemaIndexManager, as on a schema save; an index only ever changes
 * how fast a query runs, never what it returns.
 *
 * Outside a transaction, so one failed CREATE INDEX does not abort the others. A no-op on
 * the MySQL family, where field indexes are not applied (D5), and on a fresh install, which
 * has no collections yet.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $indexes = app(SchemaIndexManager::class);

        if (! $indexes->isSupported()) {
            return;
        }

        Collection::query()
            ->whereNotNull('schema')
            ->chunkById(100, function ($collections) use ($indexes): void {
                foreach ($collections as $collection) {
                    $indexes->sync($collection);
                }
            });
    }

    /**
     * Nothing to undo in the database: the code that runs after a rollback is what decides
     * the index names, and its next sync() of a collection rebuilds them its own way.
     */
    public function down(): void {}
};
