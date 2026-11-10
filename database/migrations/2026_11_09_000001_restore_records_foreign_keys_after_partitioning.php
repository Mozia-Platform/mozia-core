<?php

use App\Support\Database\RecordIntegrity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * REL-07A -- give the partitioned records table its foreign keys back.
 *
 * 2026_02_14_000007 converts records to a LIST-partitioned table by rebuilding it with raw
 * DDL. The rebuild reproduces the columns and the indexes but not the constraints, so on
 * PostgreSQL three foreign keys vanished and nothing reported it:
 *
 *   app_id        -> apps(id)        ON DELETE CASCADE   (2026_02_13_000003)
 *   collection_id -> collections(id) ON DELETE CASCADE   (2026_02_13_000003)
 *   created_by    -> app_users(id)   ON DELETE SET NULL  (2026_02_14_000005)
 *
 * Without them a record could name an app or collection that does not exist, and deleting a
 * collection left its records behind. This restores the same keys with the same ON DELETE
 * behaviour, ported from the private fix PG-INTEGRITY-03 (34752ba), with one tightening: the
 * collection key is (collection_id, app_id) -> collections(id, app_id), so a record cannot
 * name another app's collection. That needs a unique key on collections (id, app_id), which
 * `id` alone already guarantees, so it can never fail on existing data.
 *
 * PostgreSQL only, like the partitioning migration: MySQL and MariaDB never lost the
 * original keys, and are not touched. PostgreSQL 12+ propagates a key on a partitioned table
 * to every partition, including those PartitionManager creates later.
 *
 * On EXISTING data this refuses rather than damages. ADD CONSTRAINT validates every row, so
 * the violating rows are counted first and the migration stops with a message naming them.
 * It does not delete them, does not null them, and does not add the keys NOT VALID: deleting
 * is destruction, and NOT VALID would leave the guarantee silently partial.
 * `php artisan mozia:records-orphans` lists the rows; what happens to them is the operator's
 * decision. Validating takes a SHARE ROW EXCLUSIVE lock on records for the length of a scan,
 * so on a large existing table run it in a maintenance window.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $integrity = app(RecordIntegrity::class);
        $violations = $integrity->violations();

        if ($violations !== []) {
            throw new RuntimeException(
                'REL-07A: refusing to add foreign keys to records because existing rows would violate them: '
                .implode('; ', array_map(static fn (array $v): string => "{$v['count']} record(s) whose {$v['reference']}", $violations))
                .'. These rows accumulated while the keys were missing (dropped by 2026_02_14_000007). '
                .'List them with `php artisan mozia:records-orphans`, decide what should happen to them, then run migrate again. '
                .'Nothing was changed.'
            );
        }

        if (! $this->constraintExists(RecordIntegrity::COLLECTION_APP_UNIQUE)) {
            DB::statement('ALTER TABLE collections ADD CONSTRAINT '.RecordIntegrity::COLLECTION_APP_UNIQUE.' UNIQUE (id, app_id)');
        }

        foreach (RecordIntegrity::KEYS as $key) {
            if ($this->constraintExists($key['name'])) {
                continue;
            }

            DB::statement(sprintf(
                'ALTER TABLE records ADD CONSTRAINT %s FOREIGN KEY (%s) REFERENCES %s (%s) ON DELETE %s',
                $key['name'],
                implode(', ', $key['columns']),
                $key['table'],
                implode(', ', $key['references']),
                $key['on_delete'],
            ));
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        foreach (array_reverse(RecordIntegrity::KEYS) as $key) {
            DB::statement("ALTER TABLE records DROP CONSTRAINT IF EXISTS {$key['name']}");
        }

        DB::statement('ALTER TABLE collections DROP CONSTRAINT IF EXISTS '.RecordIntegrity::COLLECTION_APP_UNIQUE);
    }

    private function constraintExists(string $name): bool
    {
        return (bool) DB::scalar('SELECT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = ?)', [$name]);
    }
};
