<?php

namespace App\Services\Webhooks;

/**
 * Result of classifying one delivery attempt. `reason` / `responseSummary` are SAFE diagnostics
 * only (a short code or a bounded, redacted response snippet) — never a secret, signature,
 * token or full response body.
 */
final readonly class WebhookDeliveryResult
{
    public function __construct(
        public WebhookDeliveryOutcome $outcome,
        public ?int $statusCode = null,
        public ?string $reason = null,
        public ?int $retryAfterSeconds = null,
        public ?string $responseSummary = null,
    ) {}

    public static function delivered(int $statusCode, ?string $responseSummary = null): self
    {
        return new self(WebhookDeliveryOutcome::Delivered, $statusCode, null, null, $responseSummary);
    }

    public static function retryable(?int $statusCode, ?string $reason, ?int $retryAfterSeconds = null, ?string $responseSummary = null): self
    {
        return new self(WebhookDeliveryOutcome::Retryable, $statusCode, $reason, $retryAfterSeconds, $responseSummary);
    }

    public static function permanent(?int $statusCode, ?string $reason, ?string $responseSummary = null): self
    {
        return new self(WebhookDeliveryOutcome::Permanent, $statusCode, $reason, null, $responseSummary);
    }

    public static function unknown(?string $reason): self
    {
        return new self(WebhookDeliveryOutcome::Unknown, null, $reason, null, null);
    }
}
