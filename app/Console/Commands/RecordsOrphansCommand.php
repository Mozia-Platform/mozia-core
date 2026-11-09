<?php

namespace App\Console\Commands;

use App\Support\Database\RecordIntegrity;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * REL-07A: list the records that would stop the foreign-key migration, and change nothing.
 *
 * On PostgreSQL, records had no foreign keys between 2026_02_14_000007 and REL-07A, so an
 * installation that deleted collections in that window kept their records. The migration
 * that restores the keys refuses while such rows exist. This prints how many there are and
 * which ones (ids only, never record data) so the operator can decide -- after a backup --
 * whether to delete them or reassign them. It never does either itself.
 */
class RecordsOrphansCommand extends Command
{
    protected $signature = 'mozia:records-orphans
                            {--limit=20 : How many record ids to list per reference}';

    protected $description = 'Report records whose app, collection or author no longer exists (read-only)';

    public function handle(RecordIntegrity $integrity): int
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->info('Only PostgreSQL lost the records foreign keys; this database kept them. Nothing to report.');

            return self::SUCCESS;
        }

        $violations = $integrity->violations();

        if ($violations === []) {
            $this->info('No orphaned records. The REL-07A foreign keys can be added (`php artisan migrate`).');

            return self::SUCCESS;
        }

        foreach ($violations as $violation) {
            $this->warn("{$violation['count']} record(s) whose {$violation['reference']}.");
        }

        foreach ($integrity->samples((int) $this->option('limit')) as $sample) {
            $this->line('');
            $this->line("First records whose {$sample['reference']}:");
            $this->table(
                ['record id', 'app_id', 'collection_id'],
                array_map(static fn (object $row): array => [$row->id, $row->app_id, $row->collection_id], $sample['rows']),
            );
        }

        $this->line('');
        $this->line('Nothing was changed. Back up the database, decide for each group whether its records should be deleted or moved to an existing collection of the same app, apply that yourself, then run `php artisan migrate` again.');

        return self::FAILURE;
    }
}
