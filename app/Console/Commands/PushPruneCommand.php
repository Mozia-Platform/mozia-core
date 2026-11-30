<?php

namespace App\Console\Commands;

use App\Models\Notification;
use Illuminate\Console\Command;

/**
 * Push-05: delivery-history retention. Removes notifications (and their deliveries via the FK
 * cascade) older than the configured retention window. Default 30 days; operator-configurable via
 * `mozia.push.history_retention_days`. Only terminal/old requests are pruned.
 */
class PushPruneCommand extends Command
{
    protected $signature = 'mozia:push-prune {--days= : Override the retention window in days}';

    protected $description = 'Prune push notification history past the retention window.';

    public function handle(): int
    {
        $days = (int) ($this->option('days') ?? config('mozia.push.history_retention_days', 30));
        $days = max(1, $days);
        $cutoff = now()->subDays($days);

        $deleted = Notification::query()->where('created_at', '<', $cutoff)->delete();
        $this->info("Pruned {$deleted} push notification(s) older than {$days} day(s).");

        return self::SUCCESS;
    }
}
