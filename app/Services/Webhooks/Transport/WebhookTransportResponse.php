<?php

namespace App\Services\Webhooks\Transport;

/**
 * Outcome of one outbound HTTP attempt from a SSRF-safe transport. On a connection/validation
 * failure $connectionError is true, $statusCode is null and $errorReason is a short safe code
 * (e.g. "blocked_private_ip", "dns_resolution_failed", "connect_timeout", "redirect_blocked").
 * $bodySnippet is bounded and redacted — never a full or sensitive response body.
 */
final readonly class WebhookTransportResponse
{
    public function __construct(
        public ?int $statusCode,
        public string $bodySnippet,
        public bool $connectionError,
        public ?string $errorReason = null,
        public ?int $retryAfterSeconds = null,
    ) {}

    public static function http(int $statusCode, string $bodySnippet, ?int $retryAfterSeconds = null): self
    {
        return new self($statusCode, $bodySnippet, false, null, $retryAfterSeconds);
    }

    public static function failure(string $errorReason): self
    {
        return new self(null, '', true, $errorReason, null);
    }
}
