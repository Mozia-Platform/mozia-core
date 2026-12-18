<?php

namespace App\Services\LifecycleHooks;

use App\Enums\LifecycleHookEvent;
use App\Enums\LifecycleHookPhase;
use App\Exceptions\LifecycleHooks\LifecycleHookRecursionException;
use App\Exceptions\LifecycleHooks\LifecycleHookRejectedException;
use App\Exceptions\LifecycleHooks\LifecycleHookUnavailableException;
use App\Models\LifecycleHook;
use App\Models\LifecycleHookExecution;
use App\Services\Webhooks\Signing\WebhookSigner;
use App\Services\Webhooks\Transport\WebhookTransport;
use App\Services\Webhooks\Transport\WebhookTransportResponse;
use Illuminate\Support\Facades\Log;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;

/**
 * Runs synchronous BEFORE lifecycle hooks (Core 1.5.0). Called by RecordService BEFORE opening the
 * write transaction, so NO database lock is ever held while an external HTTP hook is awaited. Each
 * active hook is invoked in deterministic order; it may allow, allow-with-transform (only when the
 * hook permits transformation), or reject. Any failure to satisfy an active hook (timeout, non-200,
 * connection error, unparseable/oversized body) is FAIL-CLOSED: the write is refused. The returned
 * data (possibly transformed) is re-validated by RecordService inside the transaction before commit.
 */
class BeforeHookRunner
{
    public function __construct(
        private readonly WebhookTransport $transport,
        private readonly WebhookSigner $signer,
    ) {}

    public function available(): bool
    {
        return (bool) config('mozia.lifecycle_hooks.available', true);
    }

    /**
     * @param  array<string,mixed>  $proposedData
     * @param  array<string,mixed>|null  $existingRecord
     * @return array<string,mixed> the (possibly transformed) data to write
     *
     * @throws LifecycleHookRejectedException|LifecycleHookUnavailableException|LifecycleHookRecursionException
     */
    public function run(
        App $app,
        ?Collection $collection,
        string $operation,
        array $proposedData,
        ?string $recordId,
        ?array $existingRecord,
        HookContext $ctx,
    ): array {
        if (! $this->available()) {
            return $proposedData;
        }

        $events = array_map(
            static fn (LifecycleHookEvent $e): string => $e->value,
            LifecycleHookEvent::forOperation($operation, LifecycleHookPhase::Before),
        );
        if ($events === []) {
            return $proposedData;
        }

        $maxPerWrite = (int) config('mozia.lifecycle_hooks.before.max_hooks_per_write', 10);

        $hooks = LifecycleHook::query()
            ->activeFor($app->id, $collection?->id, $events)
            ->limit($maxPerWrite + 1)
            ->get();

        if ($hooks->isEmpty()) {
            return $proposedData;
        }

        // Recursion guard: a write driven by a hook endpoint carries an elevated depth. Once the
        // limit is reached, refuse rather than invoke another layer of before-hooks.
        $maxDepth = (int) config('mozia.lifecycle_hooks.before.max_depth', 3);
        if ($ctx->depth >= $maxDepth) {
            $this->record($hooks->first(), $app->id, $events[0], 'before', $recordId, 'blocked', null, 0, 'recursion_depth_exceeded', $ctx->correlationId);
            throw new LifecycleHookRecursionException;
        }

        // Bound the synchronous chain length. More active before-hooks than the cap is a
        // misconfiguration we refuse fail-closed rather than run unbounded work on the request path.
        if ($hooks->count() > $maxPerWrite) {
            $this->record($hooks->first(), $app->id, $events[0], 'before', $recordId, 'blocked', null, 0, 'too_many_before_hooks', $ctx->correlationId);
            throw new LifecycleHookUnavailableException(reason: 'too_many_before_hooks');
        }

        $connectTimeout = (int) config('mozia.lifecycle_hooks.before.connect_timeout', 3);
        $defaultTimeout = (int) config('mozia.lifecycle_hooks.before.timeout', 5);
        $maxBytes = (int) config('mozia.lifecycle_hooks.before.max_response_bytes', 65536);
        $appRef = (string) ($app->slug ?? $app->id);
        $collRef = $collection !== null ? (string) ($collection->name ?? $collection->id) : null;

        $data = $proposedData;

        foreach ($hooks as $hook) {
            $timestamp = now()->getTimestamp();
            $timeout = $hook->timeout_ms ? max(1, (int) ceil($hook->timeout_ms / 1000)) : $defaultTimeout;

            $body = LifecycleHookRequest::body(
                $appRef, $collRef, $hook->event, 'before',
                $data, $recordId, $existingRecord, $ctx->actor, $ctx->correlationId, $timestamp,
            );
            [$rawBody, $headers] = LifecycleHookRequest::build($hook, $this->signer, $timestamp, $body, $ctx->depth + 1);

            $started = hrtime(true);
            $response = $this->transport->exchange($hook->url, $rawBody, $headers, $connectTimeout, $timeout, $maxBytes);
            $durationMs = (int) ((hrtime(true) - $started) / 1_000_000);

            $decision = $this->classify($response, $hook, $data);

            // Record every invocation (history/diagnostics). Never log secrets or full bodies.
            $this->record(
                $hook, $app->id, $hook->event, 'before', $recordId,
                $decision->outcome, $response->statusCode, $durationMs,
                $decision->outcome === 'allowed' || $decision->outcome === 'transformed' ? null : ($response->errorReason ?? $decision->reason),
                $ctx->correlationId,
            );

            if ($decision->outcome === 'rejected') {
                throw new LifecycleHookRejectedException(reason: $decision->reason);
            }
            if ($decision->outcome === 'failed' || $decision->outcome === 'timeout') {
                throw new LifecycleHookUnavailableException(reason: $decision->reason);
            }
            if ($decision->outcome === 'transformed' && $decision->data !== null) {
                $data = $decision->data; // feeds the next hook in the chain
            }
        }

        return $data;
    }

    /**
     * Pure response → decision mapping. Only HTTP 200 with a valid JSON decision is honoured; any
     * other outcome is fail-closed. Transform data is applied only when the hook permits it.
     *
     * @param  array<string,mixed>  $currentData
     */
    private function classify(WebhookTransportResponse $response, LifecycleHook $hook, array $currentData): HookDecision
    {
        if ($response->connectionError || $response->statusCode === null) {
            $timeout = $response->errorReason === 'timeout';

            return HookDecision::failed($timeout ? 'timeout' : ($response->errorReason ?? 'connection_error'), $timeout);
        }
        if ($response->statusCode !== 200) {
            return HookDecision::failed('http_'.$response->statusCode);
        }

        $parsed = json_decode($response->bodySnippet, true);
        if (! is_array($parsed) || ! isset($parsed['decision'])) {
            return HookDecision::failed('unparseable_response');
        }

        $decision = (string) $parsed['decision'];
        if ($decision === 'reject') {
            $reason = isset($parsed['reason']) ? substr((string) $parsed['reason'], 0, 240) : null;

            return HookDecision::rejected($reason);
        }
        if ($decision !== 'allow') {
            return HookDecision::failed('invalid_decision');
        }

        // allow — optional transform, honoured only when the hook is permitted to transform.
        if ($hook->transform_allowed && array_key_exists('data', $parsed)) {
            if (! is_array($parsed['data'])) {
                return HookDecision::failed('invalid_transform_data');
            }

            return HookDecision::transformed($parsed['data']);
        }

        return HookDecision::allowed();
    }

    private function record(
        ?LifecycleHook $hook, int $appId, string $event, string $phase, ?string $recordId,
        string $outcome, ?int $statusCode, int $durationMs, ?string $errorReason, string $correlationId,
    ): void {
        try {
            LifecycleHookExecution::create([
                'hook_id' => $hook?->id,
                'app_id' => $appId,
                'event' => $event,
                'phase' => $phase,
                'url' => $hook?->url ?? '',
                'record_id' => $recordId,
                'outcome' => $outcome,
                'status_code' => $statusCode,
                'duration_ms' => $durationMs,
                'attempt' => 1,
                'error_reason' => $errorReason ? substr($errorReason, 0, 240) : null,
                'correlation_id' => $correlationId,
            ]);
        } catch (\Throwable $e) {
            // History is best-effort; never let an audit insert failure mask or block the hook result.
            Log::warning('lifecycle hook execution record failed', ['error' => $e->getMessage()]);
        }
    }
}
