<?php

namespace App\Jobs;

use App\Models\NotificationDelivery;
use App\Services\Push\PushDeliveryStatus;
use App\Services\Push\PushPayload;
use App\Services\Push\PushProviderOutcome;
use App\Services\Push\PushService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Delivers one notification_deliveries row (Push-04/05). The job carries ONLY the delivery id —
 * never credentials or a device token — and resolves everything from the database at run time.
 *
 * Claim fencing (Phase B §2.2): the job takes ownership of the row with a unique, per-run token in
 * one atomic UPDATE, and EVERY state transition afterwards is conditional on that token still being
 * present. So if this attempt's claim goes stale and a newer attempt (another worker, or the
 * reconciler re-dispatch) takes over, this worker's late write affects zero rows and is dropped —
 * a slow, stale worker can never overwrite the newer attempt's state. The job is the single owner
 * of the Processing transition; the reconciler only re-dispatches, it does not lease the row.
 *
 * Retries are managed on the delivery row (bounded, exponential backoff + jitter), not left to the
 * queue's blind retry, so an ambiguous (Unknown) outcome is retried within bounds and recorded
 * honestly rather than treated as a confirmed failure. Invalid-token cleanup is conditional on the
 * token used for the attempt AND on still owning the claim, so a delayed failure never removes a
 * token the device has rotated or a row a newer attempt now owns.
 */
class SendPushNotificationJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    private const MAX_ATTEMPTS = 5;

    private const BASE_BACKOFF = 10; // seconds

    /** Seconds after which an in-flight claim is considered abandoned (matches the reconciler). */
    private const STALE_SECONDS = 300;

    public int $tries = self::MAX_ATTEMPTS + 1;

    public function __construct(public int $deliveryId) {}

    public function handle(PushService $push): void
    {
        $delivery = NotificationDelivery::query()->find($this->deliveryId);
        if ($delivery === null) {
            return;
        }
        $status = PushDeliveryStatus::tryFrom($delivery->status);
        if ($status !== null && $status->isTerminal()) {
            return; // already resolved; idempotent re-run guard
        }

        // Atomic, fenced claim. A row is claimable when it is non-terminal AND either not currently
        // in flight or its in-flight claim has gone stale. If zero rows match, a live worker owns a
        // newer attempt — this (duplicate / superseded) run does nothing.
        $token = 'worker:'.gethostname().':'.getmypid().':'.Str::uuid()->toString();
        $staleBefore = now()->subSeconds(self::STALE_SECONDS);

        $claimed = NotificationDelivery::query()
            ->whereKey($this->deliveryId)
            ->whereIn('status', [
                PushDeliveryStatus::Queued->value,
                PushDeliveryStatus::RetryPending->value,
                PushDeliveryStatus::OutcomeUnknown->value,
                PushDeliveryStatus::Processing->value,
            ])
            ->where(function ($q) use ($staleBefore): void {
                // A fresh Processing row belongs to a live worker; anything else (or a stale
                // Processing row from a dead worker) is claimable.
                $q->where('status', '!=', PushDeliveryStatus::Processing->value)
                    ->orWhereNull('claimed_at')
                    ->orWhere('claimed_at', '<=', $staleBefore);
            })
            ->update([
                'status' => PushDeliveryStatus::Processing->value,
                'attempts' => DB::raw('attempts + 1'),
                'claimed_at' => now(),
                'claimed_by' => $token,
            ]);

        if ($claimed === 0) {
            return;
        }

        // Reload the row we now own, with relations.
        $delivery = NotificationDelivery::query()->with(['notification', 'installation'])->find($this->deliveryId);
        if ($delivery === null) {
            return;
        }

        $notification = $delivery->notification;
        $installation = $delivery->installation;
        if ($notification === null || $installation === null) {
            $this->fencedFinish($token, PushDeliveryStatus::Failed, 'installation_deleted');

            return;
        }

        // Phase B §2: revalidate eligibility before sending. If this notification targeted an app
        // user and the device has since been detached or reassigned (logout / account switch /
        // global sign-out), do not deliver that user's notification to it. Installation / channel
        // / all targets addressed the device directly and are unaffected.
        $target = is_array($notification->target) ? $notification->target : [];
        if (($target['mode'] ?? null) === 'app_user') {
            $wanted = array_map('intval', $target['app_user_ids'] ?? []);
            if ($installation->app_user_id === null || ! in_array((int) $installation->app_user_id, $wanted, true)) {
                $this->fencedFinish($token, PushDeliveryStatus::Cancelled, 'target_changed');

                return;
            }
        }

        $result = $push->deliver($installation, new PushPayload(
            title: (string) $notification->title,
            body: (string) $notification->body,
            data: is_array($notification->data) ? $notification->data : [],
        ));

        switch ($result->outcome) {
            case PushProviderOutcome::Accepted:
                $this->fencedFinish($token, PushDeliveryStatus::ProviderAccepted, null, [
                    'provider_message_id' => $result->providerMessageId,
                ]);
                break;

            case PushProviderOutcome::InvalidToken:
                // Conditional cleanup: only if the installation still holds the token we tried AND
                // we still own the claim. If the device rotated its token, or a newer attempt took
                // over, leave the installation alone.
                if ((string) $installation->device_token === (string) $delivery->device_token
                    && $this->stillOwned($token)) {
                    $installation->delete();
                }
                $this->fencedFinish($token, PushDeliveryStatus::Failed, $result->reason ?? 'invalid_token');
                break;

            case PushProviderOutcome::PermanentFailure:
                $this->fencedFinish($token, PushDeliveryStatus::Failed, $result->reason ?? 'permanent');
                break;

            case PushProviderOutcome::Retryable:
            case PushProviderOutcome::Unknown:
                $attempts = (int) $delivery->attempts; // reflects the incremented value from the claim
                if ($attempts < self::MAX_ATTEMPTS) {
                    $delay = $result->retryAfterSeconds ?? $this->backoffSeconds($attempts);
                    $newStatus = $result->outcome === PushProviderOutcome::Unknown
                        ? PushDeliveryStatus::OutcomeUnknown
                        : PushDeliveryStatus::RetryPending;
                    // Fenced transition back to a due state; release the claim so the next attempt
                    // can take it. Only release the queue job if we actually still owned the row.
                    $written = $this->fencedUpdate($token, [
                        'status' => $newStatus->value,
                        'last_error_code' => $result->reason,
                        'next_attempt_at' => now()->addSeconds($delay),
                        'claimed_at' => null,
                        'claimed_by' => null,
                    ]);
                    if ($written > 0) {
                        $this->release($delay);
                    }
                } else {
                    // Exhausted. Record ambiguity honestly for Unknown; a true failure otherwise.
                    $final = $result->outcome === PushProviderOutcome::Unknown
                        ? PushDeliveryStatus::OutcomeUnknown
                        : PushDeliveryStatus::Failed;
                    $this->fencedFinish($token, $final, $result->reason ?? 'retries_exhausted');
                }
                break;
        }
    }

    /**
     * Terminal (or claim-releasing) write, conditional on still owning the claim. If a newer
     * attempt has taken the row (claimed_by changed), this writes zero rows and the newer state
     * stands.
     *
     * @param  array<string, mixed>  $extra
     */
    private function fencedFinish(string $token, PushDeliveryStatus $status, ?string $errorCode, array $extra = []): void
    {
        $this->fencedUpdate($token, array_merge([
            'status' => $status->value,
            'last_error_code' => $errorCode,
            'next_attempt_at' => null,
            'claimed_at' => null,
            'claimed_by' => null,
        ], $extra));
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return int rows written (0 means a newer attempt owns the row)
     */
    private function fencedUpdate(string $token, array $attributes): int
    {
        return NotificationDelivery::query()
            ->whereKey($this->deliveryId)
            ->where('claimed_by', $token)
            ->update($attributes);
    }

    private function stillOwned(string $token): bool
    {
        return NotificationDelivery::query()
            ->whereKey($this->deliveryId)
            ->where('claimed_by', $token)
            ->exists();
    }

    /**
     * Seconds to wait before the next attempt. Named `backoffSeconds` (not `backoff`) on purpose:
     * `backoff` is reserved by Illuminate\Queue\Queue, which calls `$job->backoff()` with no
     * arguments from its own scope on every dispatch to a non-sync queue. A private `backoff(int)`
     * here fatals that dispatch on the database/redis queues used in production. This job schedules
     * its own retries on the delivery row via next_attempt_at, so it must NOT expose `backoff()`.
     */
    private function backoffSeconds(int $attempt): int
    {
        $base = min(600, self::BASE_BACKOFF * (2 ** $attempt)); // cap at 10 minutes
        $jitter = random_int(0, (int) max(1, $base / 2));        // full-ish jitter

        return $base + $jitter;
    }
}
