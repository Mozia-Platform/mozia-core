<?php

namespace App\Console\Commands;

use App\Jobs\SendPushNotificationJob;
use App\Models\Notification;
use App\Models\NotificationDelivery;
use App\Services\Push\PushDeliveryStatus;
use Illuminate\Console\Command;

/**
 * Push-05: the scheduler + durable reconciler. Run it every minute by the Laravel scheduler (on a
 * host with a persistent worker) or by cron on shared hosting (a bounded drain). It does two
 * things, both safe to run concurrently and repeatedly:
 *
 *  1. Promote scheduled notifications whose time has come (Scheduled -> Queued) and queue their
 *     delivery jobs.
 *  2. Re-dispatch "due" delivery rows — queued / retry-pending / outcome-unknown with a past
 *     next_attempt_at, plus Processing rows whose in-flight claim has gone stale (a dead worker).
 *     This is the persistent recovery path for notifications whose after-commit dispatch was lost
 *     (process died between commit and enqueue) or that are driven entirely by cron on shared
 *     hosting.
 *
 * The reconciler does NOT lease the rows it dispatches. Mutual exclusion lives entirely in
 * {@see SendPushNotificationJob}, which claims each row atomically with a fenced token before
 * sending. So two concurrent reconciler runs (or a reconciler racing the after-commit dispatch)
 * may enqueue the same delivery twice, but only one job's atomic claim wins and the other is a
 * no-op — correct on PostgreSQL, MySQL or MariaDB without SKIP LOCKED or UPDATE ... LIMIT, and
 * without a second lease lifetime that could block the worker's own claim.
 */
class PushDispatchDueCommand extends Command
{
    protected $signature = 'mozia:push-dispatch {--limit=500 : Max deliveries to dispatch per run} {--stale=300 : Seconds after which an in-flight claim is considered abandoned}';

    protected $description = 'Dispatch scheduled and due push deliveries (scheduler + reconciler).';

    public function handle(): int
    {
        $this->promoteScheduled();
        $dispatched = $this->dispatchDue((int) $this->option('limit'), (int) $this->option('stale'));
        $this->info("Dispatched {$dispatched} due push deliveries.");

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

    private function dispatchDue(int $limit, int $staleSeconds): int
    {
        $staleBefore = now()->subSeconds($staleSeconds);

        // Select due rows WITHOUT leasing them. A row is due when it is a pending state past its
        // next_attempt_at, OR a Processing row whose claim has gone stale (dead worker). The job's
        // own atomic, fenced claim decides who actually sends; a duplicate dispatch is a harmless
        // no-op there.
        $ids = NotificationDelivery::query()
            ->where(function ($q) use ($staleBefore): void {
                $q->where(function ($due): void {
                    $due->whereIn('status', [
                        PushDeliveryStatus::Queued->value,
                        PushDeliveryStatus::RetryPending->value,
                        PushDeliveryStatus::OutcomeUnknown->value,
                    ])->where(function ($t): void {
                        $t->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now());
                    });
                })->orWhere(function ($stale) use ($staleBefore): void {
                    $stale->where('status', PushDeliveryStatus::Processing->value)
                        ->whereNotNull('claimed_at')
                        ->where('claimed_at', '<=', $staleBefore);
                });
            })
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        $ids->each(fn ($id) => SendPushNotificationJob::dispatch((int) $id));

        return $ids->count();
    }
}
