<?php

namespace App\Console\Commands;

use App\Models\WebhookEvent;
use Illuminate\Console\Command;

/**
 * Core 1.4.0 webhooks: outbox/delivery-history retention, mirroring {@see PushPruneCommand}. Removes
 * webhook_events older than the configured window; their webhook_deliveries rows cascade via the FK.
 * Default 30 days, operator-configurable via `mozia.webhooks.history_retention_days`, floored at 1
 * so a misconfiguration can never delete everything.
 */
class WebhookPruneCommand extends Command
{
    protected $signature = 'mozia:webhook-prune {--days= : Override the retention window in days}';

    protected $description = 'Prune webhook event + delivery history past the retention window.';

    public function handle(): int
    {
        $days = (int) ($this->option('days') ?? config('mozia.webhooks.history_retention_days', 30));
        $days = max(1, $days);
        $cutoff = now()->subDays($days);

        $deleted = WebhookEvent::query()->where('created_at', '<', $cutoff)->delete();
        $this->info("Pruned {$deleted} webhook event(s) older than {$days} day(s).");

        return self::SUCCESS;
    }
}
