<?php

namespace App\Console\Commands;

use App\Jobs\SendWebhookDeliveryJob;
use App\Models\WebhookDelivery;
use App\Models\WebhookEvent;
use App\Services\Webhooks\Dispatch\WebhookFanoutService;
use App\Services\Webhooks\WebhookDeliveryStatus;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Core 1.4.0 webhooks: the scheduler + durable reconciler, mirroring {@see PushDispatchDueCommand}.
 * Run every minute by the Laravel scheduler (persistent worker) or by cron on shared hosting. It
 * does two things, both safe to run concurrently and repeatedly:
 *
 *  1. Fan out undispatched outbox events. Each outbox row is CLAIMED with a portable affected-rows
 *     CAS (UPDATE ... WHERE id=? AND dispatched_at IS NULL AND (claimed_at IS NULL OR stale)). Only
 *     the worker whose UPDATE touched one row owns the event; a losing racer sees 0 affected rows
 *     and skips. The owner fans the event out to eligible subscriptions (idempotent delivery
 *     inserts), stamps dispatched_at, and enqueues one delivery job per newly created delivery.
 *
 *  2. Re-dispatch due deliveries. Queued / retry-pending rows past next_attempt_at, plus Processing
 *     rows whose in-flight claim has gone stale (a dead worker), are re-enqueued WITHOUT leasing.
 *     Mutual exclusion lives entirely in {@see SendWebhookDeliveryJob}, whose own atomic fenced
 *     claim decides who actually sends — so a duplicate dispatch is a harmless no-op. Correct on
 *     PostgreSQL, MySQL or MariaDB without SKIP LOCKED or UPDATE ... LIMIT.
 */
class WebhookDispatchDueCommand extends Command
{
    protected $signature = 'mozia:webhook-dispatch {--limit=500 : Max rows to process per phase per run} {--stale=300 : Seconds after which an in-flight claim is considered abandoned}';

    protected $description = 'Fan out undispatched webhook events and re-dispatch due webhook deliveries (scheduler + reconciler).';

    public function handle(WebhookFanoutService $fanout): int
    {
        if (! config('mozia.webhooks.available')) {
            $this->info('Webhooks unavailable; nothing to dispatch.');

            return self::SUCCESS;
        }

        $limit = (int) $this->option('limit');
        $staleSeconds = (int) $this->option('stale');

        $deliveriesCreated = $this->fanOutUndispatched($fanout, $limit, $staleSeconds);
        $redispatched = $this->redispatchDue($limit, $staleSeconds);

        $this->info("Fanned out {$deliveriesCreated} new delivery(ies); re-dispatched {$redispatched} due delivery(ies).");

        return self::SUCCESS;
    }

    /**
     * Phase 1: claim undispatched outbox events (atomic affected-rows CAS), fan each claimed event
     * out to eligible subscriptions, stamp dispatched_at, and enqueue a job per new delivery.
     */
    private function fanOutUndispatched(WebhookFanoutService $fanout, int $limit, int $staleSeconds): int
    {
        $staleBefore = now()->subSeconds($staleSeconds);
        $token = $this->claimToken();
        $created = 0;

        $candidateIds = WebhookEvent::query()
            ->whereNull('dispatched_at')
            ->where(function ($q) use ($staleBefore): void {
                $q->whereNull('claimed_at')->orWhere('claimed_at', '<=', $staleBefore);
            })
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        foreach ($candidateIds as $id) {
            // Atomic claim: exactly one concurrent worker's UPDATE touches the row. A losing racer
            // (or a re-run after another worker already claimed) gets 0 affected rows and skips.
            $claimed = WebhookEvent::query()
                ->whereKey($id)
                ->whereNull('dispatched_at')
                ->where(function ($q) use ($staleBefore): void {
                    $q->whereNull('claimed_at')->orWhere('claimed_at', '<=', $staleBefore);
                })
                ->update(['claimed_at' => now(), 'claimed_by' => $token]);

            if ($claimed === 0) {
                continue;
            }

            $event = WebhookEvent::query()->find($id);
            if ($event === null) {
                continue;
            }

            $deliveryIds = $fanout->fanOut($event);
            $event->forceFill(['dispatched_at' => now()])->save();

            foreach ($deliveryIds as $deliveryId) {
                SendWebhookDeliveryJob::dispatch((int) $deliveryId);
                $created++;
            }
        }

        return $created;
    }

    /**
     * Phase 2: re-enqueue deliveries that are due (queued/retry-pending past next_attempt_at) or
     * abandoned (processing with a stale claim). No leasing here — the job's own fenced claim is the
     * mutual exclusion, so a duplicate dispatch is a harmless no-op.
     */
    private function redispatchDue(int $limit, int $staleSeconds): int
    {
        $staleBefore = now()->subSeconds($staleSeconds);

        $ids = WebhookDelivery::query()
            ->where(function ($q) use ($staleBefore): void {
                $q->where(function ($due): void {
                    $due->whereIn('status', [
                        WebhookDeliveryStatus::Queued->value,
                        WebhookDeliveryStatus::RetryPending->value,
                    ])->where(function ($t): void {
                        $t->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now());
                    });
                })->orWhere(function ($stale) use ($staleBefore): void {
                    $stale->where('status', WebhookDeliveryStatus::Processing->value)
                        ->whereNotNull('claimed_at')
                        ->where('claimed_at', '<=', $staleBefore);
                });
            })
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        $ids->each(fn ($id) => SendWebhookDeliveryJob::dispatch((int) $id));

        return $ids->count();
    }

    private function claimToken(): string
    {
        return sprintf('%s:%d:%s', gethostname() ?: 'host', getmypid() ?: 0, (string) Str::uuid());
    }
}
