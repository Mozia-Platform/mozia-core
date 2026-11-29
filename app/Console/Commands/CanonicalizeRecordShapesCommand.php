<?php

namespace App\Console\Commands;

use App\Support\Records\LegacyRecordShapes;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Stage 2 (contract 4.11, G1 in storage): store pre-1.2.0 list-shaped record `data` as the
 * index-keyed object 1.2.0 writes. A dry run unless --apply is given, batched by id,
 * idempotent: only rows whose top-level `data` is a JSON array are touched, and a second
 * run finds none. Run it after a backup, and after the D10 audit like any upgrade step.
 */
class CanonicalizeRecordShapesCommand extends Command
{
    protected $signature = 'mozia:records:canonicalize-shapes
                            {--apply : Rewrite the rows; without it nothing is changed}
                            {--app= : Only this app id}
                            {--batch=500 : Rows per batch (1-5000)}';

    protected $description = 'Store list-shaped record data written before 1.2.0 as objects (dry run unless --apply)';

    public function handle(LegacyRecordShapes $shapes): int
    {
        $appId = $this->option('app') !== null ? (int) $this->option('app') : null;
        $batch = max(1, min(5000, (int) $this->option('batch')));
        $found = $shapes->count($appId);

        if ($found === 0) {
            $this->info('No record stores its top-level data as a list. Nothing to do.');

            return self::SUCCESS;
        }

        if (! $this->option('apply')) {
            $this->warn("{$found} record(s) store their top-level data as a list. They are served as objects, but search and field filters do not match them until they are updated.");
            $this->line('Dry run: nothing was changed. Back up the database, then run again with --apply.');

            return self::SUCCESS;
        }

        $converted = 0;
        $afterId = 0;

        do {
            ['converted' => $done, 'last_id' => $lastId] = $shapes->canonicalizeBatch($afterId, $batch, $appId);
            $converted += $done;
            $afterId = $lastId ?? $afterId;
        } while ($lastId !== null);

        $remaining = $shapes->count($appId);

        Log::info('mozia:records:canonicalize-shapes', ['found' => $found, 'converted' => $converted, 'remaining' => $remaining, 'app_id' => $appId]);
        $this->info("Converted {$converted} of {$found} record(s); {$remaining} left.");

        return $remaining === 0 ? self::SUCCESS : self::FAILURE;
    }
}
