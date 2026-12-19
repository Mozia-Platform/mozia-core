<?php

namespace App\Jobs;

use App\Models\WebhookDelivery;
use App\Services\Webhooks\Signing\WebhookSigner;
use App\Services\Webhooks\Transport\WebhookTransport;
use App\Services\Webhooks\Transport\WebhookTransportResponse;
use App\Services\Webhooks\WebhookDeliveryOutcome;
use App\Services\Webhooks\WebhookDeliveryResult;
use App\Services\Webhooks\WebhookDeliveryStatus;
use App\Services\Webhooks\WebhookEventEnvelope;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Delivers one webhook_deliveries row (one event fanned out to one subscription). The job carries
 * ONLY the delivery id — never the URL, the signing secret or the body. Everything is resolved from
 * the database at run time, and the secret is decrypted off the subscription model only inside this
 * worker, never placed in the queue payload or any log.
 *
 * Claim fencing (mirrors SendPushNotificationJob verbatim): the row is taken with a unique per-run
 * token in one atomic UPDATE, and every later state transition is conditional on that token still
 * owning the row. A stale worker whose claim was superseded writes zero rows and is dropped, so it
 * can never overwrite a newer attempt's state. The job is the sole owner of the Processing
 * transition; the reconciler only re-dispatches.
 *
 * The outbound request goes through the SSRF-safe WebhookTransport, which binds the connection to a
 * validated IP (see SafeCurlWebhookTransport). Re-validation at delivery time: a subscription that
 * was soft-deleted or disabled after the delivery was queued is Cancelled, not sent.
 */
class SendWebhookDeliveryJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** Seconds after which an in-flight claim is considered abandoned (matches the reconciler). */
    private const STALE_SECONDS = 300;

    /**
     * Terminal reason for a delivery abandoned past its attempt budget: a worker was killed between
     * claim and the fenced result write, so the receiver's outcome is UNKNOWN (the request may have
     * been sent and accepted). Distinct from `retries_exhausted`, which records attempts that each
     * produced a definite retryable response. Never implies the request was NOT delivered.
     */
    private const REASON_EXHAUSTED_UNKNOWN = 'retry_exhausted_outcome_unknown';

    public int $tries;

    public function __construct(public int $deliveryId)
    {
        $this->tries = self::maxAttempts() + 1;
    }

    public function handle(WebhookTransport $transport, WebhookSigner $signer, WebhookEventEnvelope $envelope): void
    {
        $maxAttempts = self::maxAttempts();

        $delivery = WebhookDelivery::query()->find($this->deliveryId);
        if ($delivery === null) {
            return;
        }
        if ($delivery->status instanceof WebhookDeliveryStatus && $delivery->status->isTerminal()) {
            return; // already resolved; idempotent re-run guard
        }

        // Atomic, fenced claim. Claimable when non-terminal AND either not currently in flight or
        // its in-flight claim has gone stale. Zero rows → a live worker owns a newer attempt; stop.
        $token = 'worker:'.gethostname().':'.getmypid().':'.Str::uuid()->toString();
        $staleBefore = now()->subSeconds(self::STALE_SECONDS);

        $claimed = WebhookDelivery::query()
            ->whereKey($this->deliveryId)
            ->whereIn('status', [
                WebhookDeliveryStatus::Queued->value,
                WebhookDeliveryStatus::RetryPending->value,
                WebhookDeliveryStatus::Processing->value,
            ])
            ->where(function ($q) use ($staleBefore): void {
                $q->where('status', '!=', WebhookDeliveryStatus::Processing->value)
                    ->orWhereNull('claimed_at')
                    ->orWhere('claimed_at', '<=', $staleBefore);
            })
            ->update([
                'status' => WebhookDeliveryStatus::Processing->value,
                'attempts' => DB::raw('attempts + 1'),
                'claimed_at' => now(),
                'claimed_by' => $token,
                'last_attempt_at' => now(),
            ]);

        if ($claimed === 0) {
            return;
        }

        // Reload the row we now own, with its event and subscription.
        $delivery = WebhookDelivery::query()->with(['event', 'subscription'])->find($this->deliveryId);
        if ($delivery === null) {
            return;
        }

        // Persistent attempt limit across worker crashes. The claim incremented `attempts`; if it now
        // EXCEEDS the budget, prior attempts were abandoned (a worker killed between claim and the fenced
        // write) and the reconciler kept re-dispatching the stale Processing row. Terminalize under our
        // fence instead of sending again, so an endpoint whose delivery reliably kills the worker cannot
        // be re-dispatched without bound. An abandoned attempt may already have sent the request, so the
        // receiver's outcome is UNKNOWN — recorded distinctly from a confirmed failure, never as
        // duplicate-free. Only the fence holder terminalizes; the reconciler never does.
        if ((int) $delivery->attempts > $maxAttempts) {
            $this->fencedFinish($token, WebhookDeliveryStatus::Failed, self::REASON_EXHAUSTED_UNKNOWN, [
                'last_attempt_at' => now(),
            ]);

            return;
        }

        $event = $delivery->event;
        $subscription = $delivery->subscription;
        if ($event === null || $subscription === null) {
            $this->fencedFinish($token, WebhookDeliveryStatus::Cancelled, 'subscription_or_event_missing');

            return;
        }

        // Re-validate eligibility at delivery time: a subscription disabled or soft-deleted after
        // the delivery was queued must not be sent to.
        if ($subscription->trashed() || ! $subscription->enabled) {
            $this->fencedFinish($token, WebhookDeliveryStatus::Cancelled, 'subscription_inactive');

            return;
        }

        // The signing_secret cast (EncryptedPluginConfig) decrypts to an ARRAY at run time; the
        // hex secret lives under the 'secret' key. Read it only here, never into a log/payload.
        $secretConfig = $subscription->signing_secret;
        $secret = is_array($secretConfig)
            ? (string) ($secretConfig['secret'] ?? '')
            : (string) $secretConfig;
        if ($secret === '') {
            $this->fencedFinish($token, WebhookDeliveryStatus::Cancelled, 'missing_secret');

            return;
        }

        $rawBody = $envelope->toJson($event);
        $timestamp = now()->getTimestamp();
        $attempts = (int) $delivery->attempts; // incremented by the claim

        $headers = [
            'Content-Type' => 'application/json',
            'User-Agent' => 'Mozia-Webhooks/1.0',
            WebhookSigner::HEADER_ID => $delivery->id.'.'.$attempts,
            WebhookSigner::HEADER_EVENT_ID => (string) $delivery->event_id,
            WebhookSigner::HEADER_TIMESTAMP => (string) $timestamp,
            WebhookSigner::HEADER_SIGNATURE => $signer->sign($secret, $timestamp, $rawBody),
        ];

        // Deliver to the url snapshotted on the delivery at fan-out, NOT the live subscription url, so
        // an endpoint change after queueing cannot redirect this delivery (§18.12). Fall back to the
        // subscription url only if an older row has no snapshot. The SSRF transport re-validates it.
        $targetUrl = filled($delivery->target_url) ? (string) $delivery->target_url : (string) $subscription->url;

        $response = $transport->send(
            $targetUrl,
            $rawBody,
            $headers,
            (int) config('mozia.webhooks.connect_timeout', 5),
            (int) config('mozia.webhooks.timeout', 15),
            (int) config('mozia.webhooks.max_response_bytes', 2048),
        );

        $result = self::classify($response, (int) config('mozia.webhooks.max_retry_after', 3600));

        $common = [
            'last_status_code' => $result->statusCode,
            'last_error_code' => $result->reason,
            'response_summary' => $this->boundedSummary($result->responseSummary),
            'last_attempt_at' => now(),
        ];

        if ($result->outcome === WebhookDeliveryOutcome::Delivered) {
            $this->fencedFinish($token, WebhookDeliveryStatus::Delivered, null, $common + [
                'delivered_at' => now(),
            ]);

            return;
        }

        if ($result->outcome === WebhookDeliveryOutcome::Permanent) {
            $this->fencedFinish($token, WebhookDeliveryStatus::Failed, $result->reason, $common);

            return;
        }

        // Retryable or Unknown (ambiguous transport): retry within bounds, else fail.
        if ($attempts < $maxAttempts) {
            $delay = $result->retryAfterSeconds ?? $this->backoffSeconds($attempts);
            $this->fencedUpdate($token, $common + [
                'status' => WebhookDeliveryStatus::RetryPending->value,
                'next_attempt_at' => now()->addSeconds($delay),
                'claimed_at' => null,
                'claimed_by' => null,
            ]);

            return;
        }

        $this->fencedFinish($token, WebhookDeliveryStatus::Failed, $result->reason ?? 'retries_exhausted', $common);
    }

    /**
     * Pure classification of one transport response into a delivery outcome. Static and DB-free so
     * it can be unit-tested directly.
     *  - 2xx                     → Delivered
     *  - 429 / 5xx               → Retryable (Retry-After honoured, capped)
     *  - connection error        → Retryable
     *  - ambiguous timeout       → Unknown (request may have been received; retried, receiver dedupes)
     *  - 3xx / other 4xx         → Permanent
     */
    public static function classify(WebhookTransportResponse $response, int $maxRetryAfter): WebhookDeliveryResult
    {
        $summary = $response->bodySnippet !== '' ? $response->bodySnippet : null;

        if ($response->connectionError || $response->statusCode === null) {
            // A timeout is ambiguous — the endpoint may have received and acted on the request.
            if ($response->errorReason === 'timeout') {
                return WebhookDeliveryResult::unknown($response->errorReason);
            }

            return WebhookDeliveryResult::retryable(null, $response->errorReason ?? 'connection_error');
        }

        $status = $response->statusCode;

        if ($status >= 200 && $status <= 299) {
            return WebhookDeliveryResult::delivered($status, $summary);
        }

        if ($status === 429 || ($status >= 500 && $status <= 599)) {
            $retryAfter = $response->retryAfterSeconds;
            if ($retryAfter !== null) {
                $retryAfter = max(0, min($retryAfter, $maxRetryAfter));
            }

            return WebhookDeliveryResult::retryable($status, 'http_'.$status, $retryAfter, $summary);
        }

        // 3xx (not followed) and all other 4xx are permanent misconfigurations.
        return WebhookDeliveryResult::permanent($status, 'http_'.$status, $summary);
    }

    private static function maxAttempts(): int
    {
        return max(1, (int) config('mozia.webhooks.max_attempts', 8));
    }

    private function boundedSummary(?string $summary): ?string
    {
        if ($summary === null) {
            return null;
        }
        $max = (int) config('mozia.webhooks.max_response_bytes', 2048);

        return substr($summary, 0, max(0, $max));
    }

    /**
     * Terminal (or claim-releasing) write, conditional on still owning the claim. If a newer attempt
     * took the row (claimed_by changed), this writes zero rows and the newer state stands.
     *
     * @param  array<string,mixed>  $extra
     */
    private function fencedFinish(string $token, WebhookDeliveryStatus $status, ?string $errorCode, array $extra = []): void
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
     * @param  array<string,mixed>  $attributes
     * @return int rows written (0 means a newer attempt owns the row)
     */
    private function fencedUpdate(string $token, array $attributes): int
    {
        return WebhookDelivery::query()
            ->whereKey($this->deliveryId)
            ->where('claimed_by', $token)
            ->update($attributes);
    }

    /**
     * Seconds to wait before the next attempt. Named `backoffSeconds` (not `backoff`) on purpose:
     * `backoff` is reserved by Illuminate\Queue\Queue, which calls `$job->backoff()` with no
     * arguments from its own scope on every dispatch. A method named `backoff` here — private and
     * requiring an argument — made the database/redis queue fatal ("Call to private method ...").
     * This job schedules its own retries via next_attempt_at, so it must NOT expose `backoff()`.
     */
    private function backoffSeconds(int $attempt): int
    {
        $base = min(
            (int) config('mozia.webhooks.max_backoff', 3600),
            (int) config('mozia.webhooks.base_backoff', 15) * (2 ** $attempt),
        );
        $jitter = random_int(0, (int) max(1, $base / 2));

        return $base + $jitter;
    }
}
