<?php

namespace App\Console\Commands;

use App\Jobs\SendLifecycleHookDeliveryJob;
use App\Models\LifecycleHookDelivery;
use Illuminate\Console\Command;

/**
 * Core 1.5.0 lifecycle hooks: durable reconciler for AFTER-hook deliveries, mirroring the webhooks
 * dispatcher (phase 2 only — lifecycle after-hooks are enqueued directly as delivery rows inside the
 * record transaction, so there is no separate outbox fan-out). Re-enqueues deliveries that are due
 * (queued/retry_pending past next_attempt_at) or abandoned (processing with a stale claim). The job's
 * own atomic fenced claim is the mutual exclusion, so a duplicate dispatch is a harmless no-op.
 * Portable across PostgreSQL, MySQL and MariaDB (no SKIP LOCKED / UPDATE ... LIMIT).
 */
class LifecycleHookDispatchDueCommand extends Command
{
    protected $signature = 'mozia:lifecycle-hook-dispatch {--limit=500 : Max rows per run} {--stale=300 : Seconds after which an in-flight claim is abandoned}';

    protected $description = 'Re-dispatch due/abandoned lifecycle after-hook deliveries (reconciler).';

    public function handle(): int
    {
        if (! config('mozia.lifecycle_hooks.available')) {
            $this->info('Lifecycle hooks unavailable; nothing to dispatch.');

            return self::SUCCESS;
        }

        $limit = (int) $this->option('limit');
        $staleBefore = now()->subSeconds((int) $this->option('stale'));

        $ids = LifecycleHookDelivery::query()
            ->where(function ($q) use ($staleBefore): void {
                $q->where(function ($due): void {
                    $due->whereIn('status', [
                        LifecycleHookDelivery::STATUS_QUEUED,
                        LifecycleHookDelivery::STATUS_RETRY_PENDING,
                    ])->where(function ($t): void {
                        $t->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now());
                    });
                })->orWhere(function ($stale) use ($staleBefore): void {
                    $stale->where('status', LifecycleHookDelivery::STATUS_PROCESSING)
                        ->whereNotNull('claimed_at')
                        ->where('claimed_at', '<=', $staleBefore);
                });
            })
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        $ids->each(fn ($id) => SendLifecycleHookDeliveryJob::dispatch((int) $id));

        $this->info("Re-dispatched {$ids->count()} due lifecycle after-hook delivery(ies).");

        return self::SUCCESS;
    }
}
