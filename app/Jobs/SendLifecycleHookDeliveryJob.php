<?php

namespace App\Jobs;

use App\Models\LifecycleHook;
use App\Models\LifecycleHookDelivery;
use App\Models\LifecycleHookExecution;
use App\Services\LifecycleHooks\LifecycleHookRequest;
use App\Services\Webhooks\Signing\WebhookSigner;
use App\Services\Webhooks\Transport\WebhookTransport;
use App\Services\Webhooks\Transport\WebhookTransportResponse;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Delivers one AFTER lifecycle hook (one lifecycle_hook_deliveries row), post-commit, at-least-once.
 * Carries ONLY the delivery id; the URL, payload and secret are resolved from the database at run
 * time and the secret is decrypted only inside this worker, never in the queue payload or any log.
 *
 * Claim fencing mirrors SendWebhookDeliveryJob/SendPushNotificationJob verbatim: a unique per-run
 * token takes the row in one atomic UPDATE and every later transition is conditional on still owning
 * it, so a superseded worker writes zero rows. The outbound request goes through the SSRF-safe
 * transport. A hook deactivated or deleted after the delivery was queued is Cancelled, not sent.
 *
 * `backoffSeconds` (not `backoff`) on purpose: `backoff` is reserved by Illuminate\Queue\Queue and
 * called with no args from the queue scope on every async dispatch — a private `backoff(int)` fatals
 * the database/redis queue. This job schedules its own retries via next_attempt_at.
 */
class SendLifecycleHookDeliveryJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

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

    public function handle(WebhookTransport $transport, WebhookSigner $signer): void
    {
        $maxAttempts = self::maxAttempts();

        $delivery = LifecycleHookDelivery::query()->find($this->deliveryId);
        if ($delivery === null || $delivery->isTerminal()) {
            return;
        }

        $token = 'lh:'.gethostname().':'.getmypid().':'.Str::uuid()->toString();
        $staleBefore = now()->subSeconds(self::STALE_SECONDS);

        $claimed = LifecycleHookDelivery::query()
            ->whereKey($this->deliveryId)
            ->whereIn('status', [
                LifecycleHookDelivery::STATUS_QUEUED,
                LifecycleHookDelivery::STATUS_RETRY_PENDING,
                LifecycleHookDelivery::STATUS_PROCESSING,
            ])
            ->where(function ($q) use ($staleBefore): void {
                $q->where('status', '!=', LifecycleHookDelivery::STATUS_PROCESSING)
                    ->orWhereNull('claimed_at')
                    ->orWhere('claimed_at', '<=', $staleBefore);
            })
            ->update([
                'status' => LifecycleHookDelivery::STATUS_PROCESSING,
                'attempts' => DB::raw('attempts + 1'),
                'claimed_at' => now(),
                'claimed_by' => $token,
                'last_attempt_at' => now(),
            ]);

        if ($claimed === 0) {
            return;
        }

        $delivery = LifecycleHookDelivery::query()->with('hook')->find($this->deliveryId);
        if ($delivery === null) {
            return;
        }

        // Persistent attempt limit across worker crashes. The claim incremented `attempts`; if it now
        // EXCEEDS the budget, prior attempts were abandoned (a worker killed between claim and the fenced
        // write) and the reconciler kept re-dispatching the stale Processing row. Terminalize under our
        // fence instead of sending again, so a hook endpoint whose delivery reliably kills the worker
        // cannot be re-dispatched without bound. An abandoned attempt may already have sent the request,
        // so the receiver's outcome is UNKNOWN — recorded distinctly from a confirmed failure, never as
        // duplicate-free. Only the fence holder terminalizes; the reconciler never does.
        if ((int) $delivery->attempts > $maxAttempts) {
            $this->fencedFinish($token, LifecycleHookDelivery::STATUS_FAILED, self::REASON_EXHAUSTED_UNKNOWN, [
                'last_attempt_at' => now(),
            ]);
            if ($delivery->hook !== null) {
                $this->recordExecution($delivery, $delivery->hook, 'failed', null, (int) $delivery->attempts, self::REASON_EXHAUSTED_UNKNOWN);
            }

            return;
        }

        /** @var LifecycleHook|null $hook */
        $hook = $delivery->hook;
        if ($hook === null || ! $hook->active) {
            $this->fencedFinish($token, LifecycleHookDelivery::STATUS_CANCELLED, 'hook_inactive');

            return;
        }

        $secret = $hook->secretHex();
        if ($secret === '') {
            $this->fencedFinish($token, LifecycleHookDelivery::STATUS_CANCELLED, 'missing_secret');

            return;
        }

        $body = json_decode((string) $delivery->payload, true);
        if (! is_array($body)) {
            $body = [];
        }
        $timestamp = now()->getTimestamp();
        $body['timestamp'] = $timestamp;
        $attempts = (int) $delivery->attempts;

        [$rawBody, $headers] = LifecycleHookRequest::build($hook, $signer, $timestamp, $body, 1);

        $targetUrl = filled($delivery->target_url) ? (string) $delivery->target_url : (string) $hook->url;

        $response = $transport->send(
            $targetUrl,
            $rawBody,
            $headers,
            (int) config('mozia.lifecycle_hooks.after.connect_timeout', 5),
            (int) config('mozia.lifecycle_hooks.after.timeout', 15),
            (int) config('mozia.lifecycle_hooks.after.max_response_bytes', 2048),
        );

        $result = self::classify($response, (int) config('mozia.lifecycle_hooks.after.max_retry_after', 3600));
        $summary = $this->boundedSummary($response->bodySnippet);
        $common = [
            'last_status_code' => $result['status'],
            'last_error_code' => $result['reason'],
            'response_summary' => $summary,
            'last_attempt_at' => now(),
        ];

        if ($result['outcome'] === 'delivered') {
            $this->fencedFinish($token, LifecycleHookDelivery::STATUS_DELIVERED, null, $common + ['delivered_at' => now()]);
            $this->recordExecution($delivery, $hook, 'delivered', $result['status'], $attempts, null);

            return;
        }

        if ($result['outcome'] === 'permanent') {
            $this->fencedFinish($token, LifecycleHookDelivery::STATUS_FAILED, $result['reason'], $common);
            $this->recordExecution($delivery, $hook, 'failed', $result['status'], $attempts, $result['reason']);

            return;
        }

        if ($attempts < $maxAttempts) {
            $delay = $result['retry_after'] ?? $this->backoffSeconds($attempts);
            $this->fencedUpdate($token, $common + [
                'status' => LifecycleHookDelivery::STATUS_RETRY_PENDING,
                'next_attempt_at' => now()->addSeconds($delay),
                'claimed_at' => null,
                'claimed_by' => null,
            ]);

            return;
        }

        $this->fencedFinish($token, LifecycleHookDelivery::STATUS_FAILED, $result['reason'] ?? 'retries_exhausted', $common);
        $this->recordExecution($delivery, $hook, 'failed', $result['status'], $attempts, $result['reason'] ?? 'retries_exhausted');
    }

    /**
     * 2xx → delivered; 429/5xx → retryable (Retry-After honoured, capped); connection error →
     * retryable; ambiguous timeout → retryable (receiver dedupes); 3xx/other 4xx → permanent.
     *
     * @return array{outcome:string,status:?int,reason:?string,retry_after:?int}
     */
    public static function classify(WebhookTransportResponse $response, int $maxRetryAfter): array
    {
        if ($response->connectionError || $response->statusCode === null) {
            return ['outcome' => 'retryable', 'status' => null, 'reason' => $response->errorReason ?? 'connection_error', 'retry_after' => null];
        }
        $status = $response->statusCode;
        if ($status >= 200 && $status <= 299) {
            return ['outcome' => 'delivered', 'status' => $status, 'reason' => null, 'retry_after' => null];
        }
        if ($status === 429 || ($status >= 500 && $status <= 599)) {
            $retry = $response->retryAfterSeconds;
            if ($retry !== null) {
                $retry = max(0, min($retry, $maxRetryAfter));
            }

            return ['outcome' => 'retryable', 'status' => $status, 'reason' => 'http_'.$status, 'retry_after' => $retry];
        }

        return ['outcome' => 'permanent', 'status' => $status, 'reason' => 'http_'.$status, 'retry_after' => null];
    }

    private function recordExecution(LifecycleHookDelivery $delivery, LifecycleHook $hook, string $outcome, ?int $status, int $attempt, ?string $error): void
    {
        try {
            LifecycleHookExecution::create([
                'hook_id' => $hook->id,
                'app_id' => $delivery->app_id,
                'event' => $delivery->event,
                'phase' => 'after',
                'url' => (string) $delivery->target_url,
                'record_id' => $delivery->record_id,
                'outcome' => $outcome,
                'status_code' => $status,
                'duration_ms' => null,
                'attempt' => max(1, $attempt),
                'error_reason' => $error ? substr($error, 0, 240) : null,
                'correlation_id' => (string) $delivery->correlation_id,
            ]);
        } catch (\Throwable) {
            // best-effort audit
        }
    }

    private static function maxAttempts(): int
    {
        return max(1, (int) config('mozia.lifecycle_hooks.after.max_attempts', 8));
    }

    private function boundedSummary(?string $summary): ?string
    {
        if ($summary === null || $summary === '') {
            return null;
        }

        return substr($summary, 0, max(0, (int) config('mozia.lifecycle_hooks.after.max_response_bytes', 2048)));
    }

    private function fencedFinish(string $token, string $status, ?string $errorCode, array $extra = []): void
    {
        $this->fencedUpdate($token, array_merge([
            'status' => $status,
            'last_error_code' => $errorCode,
            'next_attempt_at' => null,
            'claimed_at' => null,
            'claimed_by' => null,
        ], $extra));
    }

    private function fencedUpdate(string $token, array $attributes): int
    {
        return LifecycleHookDelivery::query()
            ->whereKey($this->deliveryId)
            ->where('claimed_by', $token)
            ->update($attributes);
    }

    private function backoffSeconds(int $attempt): int
    {
        $base = min(
            (int) config('mozia.lifecycle_hooks.after.max_backoff', 3600),
            (int) config('mozia.lifecycle_hooks.after.base_backoff', 15) * (2 ** $attempt),
        );

        return $base + random_int(0, (int) max(1, $base / 2));
    }
}
