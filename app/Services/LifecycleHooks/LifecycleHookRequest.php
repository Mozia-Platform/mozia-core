<?php

namespace App\Services\LifecycleHooks;

use App\Models\LifecycleHook;
use App\Services\Webhooks\Signing\WebhookSigner;

/**
 * Builds the signed outbound request (body + headers) for a lifecycle hook, for both the synchronous
 * before-runner and the asynchronous after-worker. Reuses the webhooks HMAC-SHA256 v1 signer; the
 * header names are hook-specific (Mozia-Hook-*). The signature covers "{timestamp}.{rawBody}" exactly
 * as webhooks, so a receiver verifies the same way.
 */
final class LifecycleHookRequest
{
    public const HEADER_SIGNATURE = 'Mozia-Hook-Signature';

    public const HEADER_TIMESTAMP = 'Mozia-Hook-Timestamp';

    public const HEADER_ID = 'Mozia-Hook-Id';

    public const HEADER_EVENT = 'Mozia-Hook-Event';

    public const HEADER_PHASE = 'Mozia-Hook-Phase';

    public const HEADER_CORRELATION = 'Mozia-Hook-Correlation-Id';

    public const HEADER_DEPTH = 'Mozia-Hook-Depth';

    /**
     * @param  array<string,mixed>  $body
     * @return array{0:string,1:array<string,string>} [rawBody, headers]
     */
    public static function build(
        LifecycleHook $hook,
        WebhookSigner $signer,
        int $timestamp,
        array $body,
        int $depth,
    ): array {
        $rawBody = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($rawBody === false) {
            $rawBody = '{}';
        }

        $secret = $hook->secretHex();

        $headers = [
            'Content-Type' => 'application/json',
            'User-Agent' => 'Mozia-LifecycleHooks/1.0',
            self::HEADER_ID => (string) $hook->id,
            self::HEADER_EVENT => (string) $hook->event,
            self::HEADER_PHASE => (string) $hook->phase,
            self::HEADER_CORRELATION => (string) ($body['correlation_id'] ?? ''),
            // Server-signed depth token (tamper-evident) rather than a plaintext integer: a hook that
            // drives a further write echoes this header and Core verifies it before trusting the depth.
            self::HEADER_DEPTH => HookDepthToken::issue($depth),
            self::HEADER_TIMESTAMP => (string) $timestamp,
            self::HEADER_SIGNATURE => $secret !== '' ? $signer->sign($secret, $timestamp, $rawBody) : '',
        ];

        return [$rawBody, $headers];
    }

    /**
     * The canonical hook payload body. `proposed_data` is present for before-hooks (the data about to
     * be written, possibly already transformed by an earlier hook); `record` is the existing record
     * (updates/deletes) or the committed record (after-hooks).
     *
     * @param  array<string,mixed>|null  $proposedData
     * @param  array<string,mixed>|null  $record
     * @param  array<string,mixed>  $actor
     * @return array<string,mixed>
     */
    public static function body(
        string $appRef,
        ?string $collectionRef,
        string $event,
        string $phase,
        ?array $proposedData,
        ?string $recordId,
        ?array $record,
        array $actor,
        string $correlationId,
        int $timestamp,
    ): array {
        return array_filter([
            'app' => $appRef,
            'collection' => $collectionRef,
            'event' => $event,
            'phase' => $phase,
            'record_id' => $recordId,
            'record' => $record,
            'proposed_data' => $proposedData,
            'actor' => $actor !== [] ? $actor : null,
            'correlation_id' => $correlationId,
            'timestamp' => $timestamp,
        ], static fn ($v) => $v !== null);
    }
}
