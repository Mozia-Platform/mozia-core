<?php

namespace App\Console\Commands;

use App\Models\LifecycleHookDelivery;
use App\Models\LifecycleHookExecution;
use Illuminate\Console\Command;

/**
 * Core 1.5.0 lifecycle hooks: prune execution history and terminal deliveries older than the
 * retention window. Does not remove hooks. Mirrors mozia:webhook-prune.
 */
class LifecycleHookPruneCommand extends Command
{
    protected $signature = 'mozia:lifecycle-hook-prune {--days= : Override the retention window in days}';

    protected $description = 'Prune old lifecycle hook execution history and terminal deliveries.';

    public function handle(): int
    {
        $days = (int) ($this->option('days') ?: config('mozia.lifecycle_hooks.history_retention_days', 30));
        $cutoff = now()->subDays(max(1, $days));

        $executions = LifecycleHookExecution::query()->where('created_at', '<', $cutoff)->delete();
        $deliveries = LifecycleHookDelivery::query()
            ->whereIn('status', LifecycleHookDelivery::TERMINAL)
            ->where('updated_at', '<', $cutoff)
            ->delete();

        $this->info("Pruned {$executions} execution(s) and {$deliveries} terminal delivery(ies) older than {$days} day(s).");

        return self::SUCCESS;
    }
}
