<?php

namespace App\Services\Webhooks;

/**
 * Lifecycle of a single webhook delivery row (one event fanned out to one subscription).
 * Mirrors the push delivery state machine. "Delivered" means the endpoint returned a 2xx HTTP
 * acceptance, not that the receiver acted on it.
 */
enum WebhookDeliveryStatus: string
{
    case Queued = 'queued';
    case Processing = 'processing';
    case Delivered = 'delivered';
    case RetryPending = 'retry_pending';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    public function isTerminal(): bool
    {
        return match ($this) {
            self::Delivered, self::Failed, self::Cancelled => true,
            default => false,
        };
    }

    /** States a scheduler may (re)dispatch. */
    public function isDispatchable(): bool
    {
        return match ($this) {
            self::Queued, self::RetryPending => true,
            default => false,
        };
    }
}
