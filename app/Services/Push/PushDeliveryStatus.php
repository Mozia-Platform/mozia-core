<?php

namespace App\Services\Push;

/**
 * Precise, honest delivery states (Push-05). `ProviderAccepted` means the provider accepted the
 * message — NOT that it reached the device (Core has no device-delivery telemetry). `OutcomeUnknown`
 * records an ambiguous transport result that may or may not have been accepted; it is retried
 * within bounds and duplicate delivery is therefore possible. Core does not claim exactly-once or
 * at-most-once end-to-end delivery.
 */
enum PushDeliveryStatus: string
{
    case Scheduled = 'scheduled';           // created with a future scheduled_at, not yet queued
    case Queued = 'queued';                 // persisted and dispatched to the queue
    case Processing = 'processing';         // claimed by a worker, attempt in flight
    case ProviderAccepted = 'provider_accepted'; // provider accepted (NOT device delivery)
    case RetryPending = 'retry_pending';    // a temporary failure; will retry at next_attempt_at
    case OutcomeUnknown = 'outcome_unknown'; // ambiguous transport result; bounded retry, maybe duplicate
    case Failed = 'failed';                 // permanent failure or retries exhausted
    case Cancelled = 'cancelled';           // cancelled before a terminal provider outcome

    public function isTerminal(): bool
    {
        return in_array($this, [self::ProviderAccepted, self::Failed, self::Cancelled], true);
    }
}
