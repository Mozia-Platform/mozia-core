<?php

namespace App\Services\Push;

/**
 * The outcome of a single provider send attempt.
 *
 * `Accepted` means only that the provider accepted the message for delivery — NOT that the
 * device received it (Core has no device-delivery telemetry; that is a Cloud capability).
 * `Unknown` is deliberate: when a transport error leaves us unable to tell whether the provider
 * accepted the message (e.g. a timeout after the request was sent), we must not assume failure
 * and resend blindly, nor assume success. The delivery pipeline treats `Unknown` as a bounded,
 * carefully-logged retry with duplicate-delivery possible — never as a confirmed failure.
 */
enum PushProviderOutcome: string
{
    case Accepted = 'accepted';
    case InvalidToken = 'invalid_token';     // permanent: the device token is gone/unregistered
    case Retryable = 'retryable';            // temporary: 5xx / 429 / throttling
    case PermanentFailure = 'permanent_failure'; // auth, payload-too-large, bad request
    case Unknown = 'unknown';                // ambiguous: cannot determine acceptance

    public function isPermanent(): bool
    {
        return $this === self::InvalidToken || $this === self::PermanentFailure;
    }

    public function isRetryable(): bool
    {
        return $this === self::Retryable || $this === self::Unknown;
    }
}
