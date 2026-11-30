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

/**
 * Delivers one notification_deliveries row (Push-04/05). The job carries ONLY the delivery id —
 * never credentials or a device token — and resolves everything from the database at run time.
 *
 * Retries are managed on the delivery row (bounded, exponential backoff + jitter), not left to the
 * queue's blind retry, so an ambiguous (Unknown) outcome is retried within bounds and recorded
 * honestly rather than treated as a confirmed failure. Invalid-token cleanup is conditional on the
 * token used for the attempt, so a delayed failure never removes a token the device has rotated.
 */
class SendPushNotificationJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    private const MAX_ATTEMPTS = 5;

    private const BASE_BACKOFF = 10; // seconds

    public int $tries = self::MAX_ATTEMPTS + 1;

    public function __construct(public int $deliveryId) {}

    public function handle(PushService $push): void
    {
        /** @var NotificationDelivery|null $delivery */
        $delivery = NotificationDelivery::query()->with(['notification', 'installation'])->find($this->deliveryId);
        if ($delivery === null) {
            return;
        }
        $status = PushDeliveryStatus::tryFrom($delivery->status);
        if ($status !== null && $status->isTerminal()) {
            return; // already resolved; idempotent re-run guard
        }

        $notification = $delivery->notification;
        $installation = $delivery->installation;
        if ($notification === null || $installation === null) {
            $this->finish($delivery, PushDeliveryStatus::Failed, 'installation_deleted');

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
                $this->finish($delivery, PushDeliveryStatus::Cancelled, 'target_changed');

                return;
            }
        }

        // Mark in-flight with a fresh claim stamp. If this worker dies mid-send, the claim goes
        // stale and the reconciler recovers the row (a Processing row with a recent claim is left
        // alone, so an active attempt is never double-sent).
        $delivery->status = PushDeliveryStatus::Processing->value;
        $delivery->attempts = (int) $delivery->attempts + 1;
        $delivery->claimed_at = now();
        $delivery->claimed_by = 'worker:'.gethostname().':'.getmypid();
        $delivery->save();

        $result = $push->deliver($installation, new PushPayload(
            title: (string) $notification->title,
            body: (string) $notification->body,
            data: is_array($notification->data) ? $notification->data : [],
        ));

        switch ($result->outcome) {
            case PushProviderOutcome::Accepted:
                $delivery->provider_message_id = $result->providerMessageId;
                $this->finish($delivery, PushDeliveryStatus::ProviderAccepted, null);
                break;

            case PushProviderOutcome::InvalidToken:
                // Conditional cleanup: only if the installation still holds the token we tried. If
                // the device has rotated its token since this attempt, leave the new one alone.
                if ((string) $installation->device_token === (string) $delivery->device_token) {
                    $installation->delete();
                }
                $this->finish($delivery, PushDeliveryStatus::Failed, $result->reason ?? 'invalid_token');
                break;

            case PushProviderOutcome::PermanentFailure:
                $this->finish($delivery, PushDeliveryStatus::Failed, $result->reason ?? 'permanent');
                break;

            case PushProviderOutcome::Retryable:
            case PushProviderOutcome::Unknown:
                if ($delivery->attempts < self::MAX_ATTEMPTS) {
                    $delay = $result->retryAfterSeconds ?? $this->backoff((int) $delivery->attempts);
                    $delivery->status = ($result->outcome === PushProviderOutcome::Unknown
                        ? PushDeliveryStatus::OutcomeUnknown
                        : PushDeliveryStatus::RetryPending)->value;
                    $delivery->last_error_code = $result->reason;
                    $delivery->next_attempt_at = now()->addSeconds($delay);
                    $delivery->save();
                    $this->release($delay);
                } else {
                    // Exhausted. Record ambiguity honestly for Unknown; a true failure otherwise.
                    $final = $result->outcome === PushProviderOutcome::Unknown
                        ? PushDeliveryStatus::OutcomeUnknown
                        : PushDeliveryStatus::Failed;
                    $this->finish($delivery, $final, $result->reason ?? 'retries_exhausted');
                }
                break;
        }
    }

    private function finish(NotificationDelivery $delivery, PushDeliveryStatus $status, ?string $errorCode): void
    {
        $delivery->status = $status->value;
        $delivery->last_error_code = $errorCode;
        $delivery->next_attempt_at = null;
        $delivery->claimed_at = null;
        $delivery->claimed_by = null;
        $delivery->save();
    }

    private function backoff(int $attempt): int
    {
        $base = min(600, self::BASE_BACKOFF * (2 ** $attempt)); // cap at 10 minutes
        $jitter = random_int(0, (int) max(1, $base / 2));        // full-ish jitter

        return $base + $jitter;
    }
}
