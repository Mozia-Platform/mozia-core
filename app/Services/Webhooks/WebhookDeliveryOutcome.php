<?php

namespace App\Services\Webhooks;

/**
 * Classification of one outbound delivery attempt. Transport/4xx/5xx mapping lives in the
 * delivery job; this enum is the vocabulary. Unknown = ambiguous transport (the request may or
 * may not have reached the endpoint); it is retried within bounds and the receiver must
 * deduplicate on the event id.
 */
enum WebhookDeliveryOutcome: string
{
    case Delivered = 'delivered';
    case Retryable = 'retryable';
    case Permanent = 'permanent';
    case Unknown = 'unknown';

    public function isRetryable(): bool
    {
        return $this === self::Retryable || $this === self::Unknown;
    }

    public function isPermanent(): bool
    {
        return $this === self::Permanent;
    }
}
