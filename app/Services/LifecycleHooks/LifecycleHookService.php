<?php

namespace App\Services\LifecycleHooks;

use App\Enums\LifecycleHookEvent;
use App\Enums\LifecycleHookPhase;
use App\Models\LifecycleHook;
use App\Models\LifecycleHookExecution;
use App\Models\MoziaFunction;
use App\Services\Webhooks\Signing\WebhookSigner;
use App\Services\Webhooks\Transport\WebhookTransport;
use App\Services\Webhooks\Transport\WebhookTransportResponse;
use App\Support\PrincipalDTO;
use Illuminate\Support\Str;
use Modules\Apps\app\Models\App;

/**
 * Management operations on lifecycle hooks and their diagnostics (Core 1.5.0). Mirrors the webhooks
 * subscription service: the plaintext signing secret is minted here and returned to the caller
 * exactly once (create / rotate); it is never read back for an API response, only re-signed at
 * execution time through the encrypted `signing_secret` cast.
 *
 * Destination URLs are validated through the SSRF-safe transport at configuration time; the
 * authoritative re-check still happens at connect time inside the before-runner / after-worker.
 */
class LifecycleHookService
{
    /** The array key the encrypted-config cast stores the hex secret under. */
    private const SECRET_KEY = 'secret';

    public function __construct(
        private readonly WebhookTransport $transport,
        private readonly WebhookSigner $signer,
    ) {}

    /**
     * Create a lifecycle hook and reveal its signing secret once.
     *
     * @param  array<string,mixed>  $data  Validated: url, event, optional collection_id, priority,
     *                                     timeout_ms, transform_allowed, active, description.
     * @return array{hook: LifecycleHook, secret: string}
     */
    public function create(App $app, array $data, ?PrincipalDTO $principal = null): array
    {
        $isFunction = ($data['target_kind'] ?? LifecycleHook::TARGET_URL) === LifecycleHook::TARGET_FUNCTION;
        if ($isFunction) {
            $fnId = $this->resolveFunctionTarget($app, $data, (string) $data['event']);
        } else {
            $this->transport->assertDestinationAllowed($data['url']);
        }

        $secret = $this->signer->generateSecret();

        $hook = new LifecycleHook;
        $hook->app_id = $app->id;
        $hook->collection_id = $data['collection_id'] ?? null;
        $hook->event = $data['event'];
        // A function target stores a non-delivered sentinel URL (url is NOT NULL + part of the unique
        // index); it is never fetched. The after-dispatcher routes it to the function instead.
        $hook->target_kind = $isFunction ? LifecycleHook::TARGET_FUNCTION : LifecycleHook::TARGET_URL;
        $hook->target_function_id = $isFunction ? $fnId : null;
        $hook->url = $isFunction ? 'mozia-function:'.$fnId : $data['url'];
        $hook->signing_secret = [self::SECRET_KEY => $secret];
        $hook->secret_version = 1;
        $hook->active = array_key_exists('active', $data) ? (bool) $data['active'] : true;
        $hook->priority = array_key_exists('priority', $data) ? (int) $data['priority'] : 0;
        $hook->timeout_ms = $data['timeout_ms'] ?? null;
        // transform_allowed is before-only; the form request rejects it on an after event.
        $hook->transform_allowed = array_key_exists('transform_allowed', $data) ? (bool) $data['transform_allowed'] : false;
        $hook->description = $data['description'] ?? null;
        $hook->created_by_type = $this->provenanceType($principal);
        $hook->created_by_id = $this->provenanceId($principal);
        $hook->save();

        return ['hook' => $hook, 'secret' => $secret];
    }

    /**
     * Update mutable fields. The event and the secret are never changed here (event is immutable;
     * the secret is rotate-secret only).
     *
     * @param  array<string,mixed>  $data
     */
    public function update(LifecycleHook $hook, array $data): LifecycleHook
    {
        if (array_key_exists('url', $data) && $data['url'] !== null) {
            $this->transport->assertDestinationAllowed($data['url']);
            $hook->url = $data['url'];
        }

        if (array_key_exists('collection_id', $data)) {
            $hook->collection_id = $data['collection_id'];
        }

        if (array_key_exists('active', $data) && $data['active'] !== null) {
            $hook->active = (bool) $data['active'];
        }

        if (array_key_exists('priority', $data) && $data['priority'] !== null) {
            $hook->priority = (int) $data['priority'];
        }

        if (array_key_exists('timeout_ms', $data)) {
            $hook->timeout_ms = $data['timeout_ms'];
        }

        if (array_key_exists('transform_allowed', $data) && $data['transform_allowed'] !== null) {
            $hook->transform_allowed = (bool) $data['transform_allowed'];
        }

        if (array_key_exists('description', $data)) {
            $hook->description = $data['description'];
        }

        $hook->save();

        return $hook;
    }

    /**
     * Validate a function target: the function must belong to this app, and the event must be an AFTER
     * event (a synchronous before-hook→function is deferred in 1.6.0). Returns the function id.
     *
     * @param  array<string,mixed>  $data
     */
    private function resolveFunctionTarget(App $app, array $data, string $event): int
    {
        $fnId = (int) ($data['target_function_id'] ?? 0);
        $function = $fnId > 0
            ? MoziaFunction::query()->whereKey($fnId)->where('app_id', $app->id)->first()
            : null;
        if ($function === null) {
            throw new \InvalidArgumentException('The target function does not belong to this app.');
        }
        if (LifecycleHookEvent::from($event)->phase() !== LifecycleHookPhase::After) {
            throw new \InvalidArgumentException('A function target is only supported on an after-event (before-hook→function is deferred in 1.6.0).');
        }

        return (int) $function->id;
    }

    public function activate(LifecycleHook $hook): LifecycleHook
    {
        $hook->active = true;
        $hook->save();

        return $hook;
    }

    public function deactivate(LifecycleHook $hook): LifecycleHook
    {
        $hook->active = false;
        $hook->save();

        return $hook;
    }

    /**
     * Mint a new signing secret, bump the version, and reveal the plaintext once.
     *
     * @return array{hook: LifecycleHook, secret: string}
     */
    public function rotateSecret(LifecycleHook $hook): array
    {
        $secret = $this->signer->generateSecret();

        $hook->signing_secret = [self::SECRET_KEY => $secret];
        $hook->secret_version = (int) $hook->secret_version + 1;
        $hook->save();

        return ['hook' => $hook, 'secret' => $secret];
    }

    public function delete(LifecycleHook $hook): void
    {
        $hook->delete();
    }

    /**
     * Send one synthetic, SSRF-checked, signed request to a hook and record its outcome as an
     * execution. A before hook is probed with exchange() (its JSON decision is parsed intact); an
     * after hook with send(). No record is created or mutated — this is a diagnostics-only probe.
     *
     * @return array<string,mixed> the recorded outcome projection
     */
    public function test(App $app, LifecycleHook $hook): array
    {
        $isBefore = $hook->eventEnum()->isBefore();
        $correlationId = Str::uuid()->toString();
        $timestamp = now()->getTimestamp();

        $appRef = (string) ($app->slug ?? $app->id);
        $collRef = $hook->collection_id !== null ? (string) $hook->collection_id : null;
        $proposedData = $isBefore ? ['__mozia_test' => true] : null;
        $record = $isBefore ? null : ['__mozia_test' => true];

        $body = LifecycleHookRequest::body(
            $appRef, $collRef, $hook->event, $hook->phase,
            $proposedData, null, $record, ['type' => 'test'], $correlationId, $timestamp,
        );
        [$rawBody, $headers] = LifecycleHookRequest::build($hook, $this->signer, $timestamp, $body, 0);

        $connectTimeout = (int) config(
            $isBefore ? 'mozia.lifecycle_hooks.before.connect_timeout' : 'mozia.lifecycle_hooks.after.connect_timeout',
            $isBefore ? 3 : 5,
        );
        $timeout = $hook->timeout_ms
            ? max(1, (int) ceil($hook->timeout_ms / 1000))
            : (int) config(
                $isBefore ? 'mozia.lifecycle_hooks.before.timeout' : 'mozia.lifecycle_hooks.after.timeout',
                $isBefore ? 5 : 15,
            );
        $maxBytes = (int) config(
            $isBefore ? 'mozia.lifecycle_hooks.before.max_response_bytes' : 'mozia.lifecycle_hooks.after.max_response_bytes',
            $isBefore ? 65536 : 2048,
        );

        $started = hrtime(true);
        $response = $isBefore
            ? $this->transport->exchange($hook->url, $rawBody, $headers, $connectTimeout, $timeout, $maxBytes)
            : $this->transport->send($hook->url, $rawBody, $headers, $connectTimeout, $timeout, $maxBytes);
        $durationMs = (int) ((hrtime(true) - $started) / 1_000_000);

        [$outcome, $errorReason] = $isBefore
            ? $this->classifyBefore($response, $hook)
            : $this->classifyAfter($response);

        $execution = LifecycleHookExecution::create([
            'hook_id' => $hook->id,
            'app_id' => $app->id,
            'event' => $hook->event,
            'phase' => $hook->phase,
            'url' => $hook->url,
            'record_id' => null,
            'outcome' => $outcome,
            'status_code' => $response->statusCode,
            'duration_ms' => $durationMs,
            'attempt' => 1,
            'error_reason' => $errorReason !== null ? substr($errorReason, 0, 240) : null,
            'correlation_id' => $correlationId,
        ]);

        return [
            'outcome' => $outcome,
            'status_code' => $response->statusCode,
            'duration_ms' => $durationMs,
            'correlation_id' => $correlationId,
            'error_reason' => $execution->error_reason,
            'execution_id' => $execution->id,
        ];
    }

    /**
     * Classify a synthetic before-hook response the same way the before-runner does: only HTTP 200
     * with a valid JSON decision is honoured; anything else is a fail-closed outcome.
     *
     * @return array{0:string,1:?string} [outcome, errorReason]
     */
    private function classifyBefore(WebhookTransportResponse $response, LifecycleHook $hook): array
    {
        if ($response->connectionError || $response->statusCode === null) {
            $timeout = $response->errorReason === 'timeout';

            return [$timeout ? 'timeout' : 'failed', $timeout ? 'timeout' : ($response->errorReason ?? 'connection_error')];
        }
        if ($response->statusCode !== 200) {
            return ['failed', 'http_'.$response->statusCode];
        }

        $parsed = json_decode($response->bodySnippet, true);
        if (! is_array($parsed) || ! isset($parsed['decision'])) {
            return ['failed', 'unparseable_response'];
        }

        $decision = (string) $parsed['decision'];
        if ($decision === 'reject') {
            return ['rejected', isset($parsed['reason']) ? substr((string) $parsed['reason'], 0, 240) : null];
        }
        if ($decision !== 'allow') {
            return ['failed', 'invalid_decision'];
        }

        if ($hook->transform_allowed && array_key_exists('data', $parsed)) {
            return is_array($parsed['data']) ? ['transformed', null] : ['failed', 'invalid_transform_data'];
        }

        return ['allowed', null];
    }

    /**
     * Classify a synthetic after-hook response: any 2xx is accepted (delivered), anything else fails.
     *
     * @return array{0:string,1:?string} [outcome, errorReason]
     */
    private function classifyAfter(WebhookTransportResponse $response): array
    {
        if ($response->connectionError || $response->statusCode === null) {
            $timeout = $response->errorReason === 'timeout';

            return [$timeout ? 'timeout' : 'failed', $timeout ? 'timeout' : ($response->errorReason ?? 'connection_error')];
        }

        if ($response->statusCode >= 200 && $response->statusCode < 300) {
            return ['delivered', null];
        }

        return ['failed', 'http_'.$response->statusCode];
    }

    private function provenanceType(?PrincipalDTO $principal): ?string
    {
        if ($principal === null) {
            return null;
        }

        return $principal->isKey() ? 'key' : ($principal->isDashboardUser() ? 'dashboard' : null);
    }

    private function provenanceId(?PrincipalDTO $principal): ?string
    {
        if ($principal?->isKey()) {
            return ((string) ($principal->appKey?->id ?? '')) ?: null;
        }

        if ($principal?->isDashboardUser()) {
            return ((string) ($principal->dashboardUserId ?? '')) ?: null;
        }

        return null;
    }
}
