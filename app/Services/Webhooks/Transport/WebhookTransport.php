<?php

namespace App\Services\Webhooks\Transport;

/**
 * SSRF-safe outbound transport for webhook deliveries. Implementations MUST bind destination
 * validation to the actual network connection (resolve the host, reject if ANY resolved address
 * is private/loopback/link-local/metadata/reserved/mapped, then connect to a validated address
 * while preserving Host, SNI and certificate verification), disable redirects, enforce the
 * scheme/port allowlist, and cap the response body. See SafeCurlWebhookTransport.
 */
interface WebhookTransport
{
    /**
     * @param  array<string,string>  $headers
     */
    public function send(
        string $url,
        string $rawBody,
        array $headers,
        int $connectTimeout,
        int $timeout,
        int $maxResponseBytes,
    ): WebhookTransportResponse;

    /**
     * Same SSRF-validated, bounded request as send(), but the returned body is control-stripped and
     * size-bounded WITHOUT hex-redaction, so a synchronous `before` lifecycle hook can parse its JSON
     * decision/transform intact (Core 1.5.0). Shares one destination-validation path with send().
     *
     * @param  array<string,string>  $headers
     */
    public function exchange(
        string $url,
        string $rawBody,
        array $headers,
        int $connectTimeout,
        int $timeout,
        int $maxResponseBytes,
    ): WebhookTransportResponse;

    /**
     * Configuration-time destination check (same parse/resolve/deny policy as send(), without
     * the request). Throws \App\Services\Webhooks\Transport\WebhookDestinationException on a
     * rejected destination. The authoritative check still runs at connection time in send().
     */
    public function assertDestinationAllowed(string $url): void;
}
