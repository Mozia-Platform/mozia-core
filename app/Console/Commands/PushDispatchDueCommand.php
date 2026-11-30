<?php

namespace App\Console\Commands;

use App\Jobs\SendPushNotificationJob;
use App\Models\Notification;
use App\Models\NotificationDelivery;
use App\Services\Push\PushDeliveryStatus;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Push-05: the scheduler + durable reconciler. Run it every minute by the Laravel scheduler (on a
 * host with a persistent worker) or by cron on shared hosting (a bounded drain). It does two
 * things, both safe to run concurrently and repeatedly:
 *
 *  1. Promote scheduled notifications whose time has come (Scheduled -> Queued) and queue their
 *     delivery jobs.
 *  2. Re-dispatch "due" delivery rows that are queued, retry-pending or outcome-unknown with a
 *     past next_attempt_at — the persistent recovery path for notifications whose after-commit
 *     dispatch was lost (process died between commit and enqueue) or that are driven entirely by
 *     cron on shared hosting.
 *
 * Claiming is engine-portable: a run stamps a unique token on the rows it is taking (an UPDATE
 * guarded on an unclaimed / stale claim), then selects back only its own token to enqueue — so two
 * concurrent runs never dispatch the same delivery, on PostgreSQL, MySQL or MariaDB, without
 * relying on SKIP LOCKED or UPDATE ... LIMIT.
 */
class PushDispatchDueCommand extends Command
{
    protected $signature = 'mozia:push-dispatch {--limit=500 : Max deliveries to claim per run} {--stale=300 : Seconds after which a claim is considered abandoned}';

    protected $description = 'Dispatch scheduled and due push deliveries (scheduler + reconciler).';

    public function handle(): int
    {
        $this->promoteScheduled();
        $claimed = $this->claimAndDispatchDue((int) $this->option('limit'), (int) $this->option('stale'));
        $this->info("Dispatched {$claimed} due push deliveries.");

        return self::SUCCESS;
    }

    private function promoteScheduled(): void
    {
        Notification::query()
            ->where('status', PushDeliveryStatus::Scheduled->value)
            ->whereNotNull('scheduled_at')
            ->where('scheduled_at', '<=', now())
            ->get()
            ->each(function (Notification $n): void {
                $n->update(['status' => PushDeliveryStatus::Queued->value]);
                $n->deliveries()
                    ->where('status', PushDeliveryStatus::Scheduled->value)
                    ->update(['status' => PushDeliveryStatus::Queued->value, 'next_attempt_at' => now()]);
            });
    }

    private function claimAndDispatchDue(int $limit, int $staleSeconds): int
    {
        $token = (string) Str::uuid();
        $dueStatuses = [
            PushDeliveryStatus::Queued->value,
            PushDeliveryStatus::RetryPending->value,
            PushDeliveryStatus::OutcomeUnknown->value,
            // Recover abandoned in-flight attempts: a Processing row is reclaimed ONLY once its
            // claim is stale (the claimed_at guard below), so an active worker is never disturbed.
            PushDeliveryStatus::Processing->value,
        ];
        $staleBefore = now()->subSeconds($staleSeconds);

        // Portable claim: stamp this run's token on due, unclaimed-or-stale rows.
        NotificationDelivery::query()
            ->whereIn('status', $dueStatuses)
            ->where(function ($q): void {
                $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now());
            })
            ->where(function ($q) use ($staleBefore): void {
                $q->whereNull('claimed_at')->orWhere('claimed_at', '<=', $staleBefore);
            })
            ->whereKey(
                NotificationDelivery::query() // bound the claim set in an engine-portable way
                    ->whereIn('status', $dueStatuses)
                    ->orderBy('id')
                    ->limit($limit)
                    ->pluck('id')
            )
            ->update(['claimed_at' => now(), 'claimed_by' => $token]);

        $ids = NotificationDelivery::query()->where('claimed_by', $token)->pluck('id');
        $ids->each(fn ($id) => SendPushNotificationJob::dispatch((int) $id));

        return $ids->count();
    }
}
