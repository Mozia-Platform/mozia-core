<?php

namespace App\Console\Commands;

use App\Support\Retention\RetentionPruner;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * REL-07B: prune rows that have outlived their purpose, under an explicit policy.
 *
 * Nothing is pruned without a configured period (`mozia.retention.*`, all unset by
 * default), and nothing here touches record data, record version history or analytics.
 * `--dry-run` reports exact candidate counts and changes nothing. A real run deletes in
 * bounded batches per app (`--batch`, `--max-batches`), holds a lock so two runs never
 * overlap, and prints and logs counts only -- never a row.
 *
 * Expired Dashboard sessions, failed jobs, Fortify password resets and Sanctum tokens
 * already have Laravel's own pruning; see `routes/console.php`, which schedules all of
 * it only when `MOZIA_RETENTION_SCHEDULE=true`.
 */
class PruneRetentionCommand extends Command
{
    protected $signature = 'mozia:prune
                            {--dry-run : Count what would be deleted; delete nothing}
                            {--category=* : Only these categories (default: all with a policy)}
                            {--app= : Only this app id}
                            {--batch= : Rows per delete statement (default mozia.retention.batch_size)}
                            {--max-batches= : Batches per app and category in one run (default mozia.retention.max_batches)}
                            {--force : Do not ask for confirmation}';

    protected $description = 'Delete expired sessions, expired one-time tokens and old request logs, per configured retention policy';

    /** Long enough for a large run; released as soon as the run ends. */
    protected const LOCK_SECONDS = 3600;

    public function handle(RetentionPruner $pruner): int
    {
        $categories = $this->option('category') ?: array_keys(RetentionPruner::CATEGORIES);
        $unknown = array_diff($categories, array_keys(RetentionPruner::CATEGORIES));

        if ($unknown !== []) {
            $this->error('Unknown category: '.implode(', ', $unknown).'. Known: '.implode(', ', array_keys(RetentionPruner::CATEGORIES)).'.');

            return self::FAILURE;
        }

        $batch = (int) ($this->option('batch') ?? config('mozia.retention.batch_size', 1000));
        $maxBatches = (int) ($this->option('max-batches') ?? config('mozia.retention.max_batches', 100));

        if ($batch < 1 || $batch > 10000 || $maxBatches < 1) {
            $this->error('--batch must be between 1 and 10000, and --max-batches at least 1.');

            return self::FAILURE;
        }

        // One cutoff per category for the whole run.
        $now = CarbonImmutable::now();
        $plan = [];

        foreach ($categories as $category) {
            try {
                $period = $pruner->period($category);
            } catch (InvalidArgumentException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            if ($period === null) {
                $this->line("{$category}: no retention policy configured; kept.");

                continue;
            }

            $plan[$category] = $pruner->cutoff($period, $now);
        }

        if ($plan === []) {
            $this->info('Nothing to do: no selected category has a retention policy.');

            return self::SUCCESS;
        }

        $appIds = $this->appIds();
        $counts = [];

        foreach ($plan as $category => $cutoff) {
            $counts[$category] = 0;
            foreach ($appIds as $appId) {
                $counts[$category] += $pruner->candidates($category, $appId, $cutoff);
            }
        }

        $this->table(
            ['Category', 'Kind', 'Older than', 'Candidates'],
            array_map(fn (string $c): array => [
                $c, RetentionPruner::CATEGORIES[$c]['kind'], $plan[$c]->toDateTimeString(), $counts[$c],
            ], array_keys($plan)),
        );

        if ($this->option('dry-run')) {
            $this->info('Dry run: nothing was deleted.');

            return self::SUCCESS;
        }

        if (array_sum($counts) === 0) {
            $this->info('Nothing is eligible. Nothing was deleted.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('Delete these rows? They cannot be recovered except from a backup.')) {
            $this->line('Not confirmed. Nothing was deleted.');

            return self::FAILURE;
        }

        $lock = Cache::lock('mozia:prune', self::LOCK_SECONDS);

        if (! $lock->get()) {
            $this->error('Another mozia:prune run holds the lock. Nothing was deleted.');

            return self::FAILURE;
        }

        try {
            $deleted = [];
            $remaining = [];

            foreach ($plan as $category => $cutoff) {
                $deleted[$category] = 0;
                $remaining[$category] = 0;

                foreach ($appIds as $appId) {
                    $result = $pruner->prune($category, $appId, $cutoff, $batch, $maxBatches);
                    $deleted[$category] += $result['deleted'];
                    $remaining[$category] += $result['remaining'];
                }

                $this->line("{$category}: deleted {$deleted[$category]}, still eligible {$remaining[$category]}.");
            }
        } finally {
            $lock->release();
        }

        // Counts only: the rows were credentials, request bodies and addresses.
        Log::info('mozia:prune finished.', [
            'deleted' => $deleted,
            'remaining' => $remaining,
            'app' => $this->option('app') ? (int) $this->option('app') : 'all',
        ]);

        if (array_sum($remaining) > 0) {
            $this->comment('The per-run bound was reached; the rest is deleted by the next run.');
        }

        return self::SUCCESS;
    }

    /**
     * Every app that may own rows, soft-deleted ones included: their rows age too.
     *
     * @return list<int>
     */
    protected function appIds(): array
    {
        if ($this->option('app')) {
            return [(int) $this->option('app')];
        }

        return DB::table('apps')->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }
}
