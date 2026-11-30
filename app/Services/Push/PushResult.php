<?php

namespace App\Services\Push;

/**
 * The structured result of a provider send attempt. Replaces the old `bool` return so the
 * delivery pipeline can distinguish acceptance, a dead token, a temporary failure, a permanent
 * failure, and an ambiguous (unknown) outcome — and classify retries accordingly.
 *
 * `reason` and `providerStatus` are safe diagnostics only (codes/short messages). Device tokens,
 * provider tokens, and credentials are NEVER placed here.
 */
final class PushResult
{
    public function __construct(
        public readonly PushProviderOutcome $outcome,
        public readonly ?string $providerMessageId = null,
        public readonly ?int $providerStatus = null,
        public readonly ?string $reason = null,
        public readonly ?int $retryAfterSeconds = null,
    ) {}

    public static function accepted(?string $providerMessageId = null, ?int $status = null): self
    {
        return new self(PushProviderOutcome::Accepted, $providerMessageId, $status);
    }

    public static function invalidToken(?int $status = null, ?string $reason = null): self
    {
        return new self(PushProviderOutcome::InvalidToken, null, $status, $reason);
    }

    public static function retryable(?int $status = null, ?string $reason = null, ?int $retryAfter = null): self
    {
        return new self(PushProviderOutcome::Retryable, null, $status, $reason, $retryAfter);
    }

    public static function permanent(?int $status = null, ?string $reason = null): self
    {
        return new self(PushProviderOutcome::PermanentFailure, null, $status, $reason);
    }

    public static function unknown(?string $reason = null): self
    {
        return new self(PushProviderOutcome::Unknown, null, null, $reason);
    }
}
