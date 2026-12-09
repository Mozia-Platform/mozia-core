<?php

namespace App\Services\Webhooks;

use App\Contracts\DomainEventOutbox;
use DateTimeInterface;

/**
 * No-op outbox: the default binding when webhooks are unavailable. Core mutation services call
 * into it with zero effect, so turning webhooks off (or shipping Core without the feature
 * enabled) leaves record mutation behaviour unchanged.
 */
final class NullDomainEventOutbox implements DomainEventOutbox
{
    public function record(
        string $eventId,
        string $type,
        int $appId,
        string $resourceType,
        int|string $resourceId,
        ?int $collectionId,
        DateTimeInterface $occurredAt,
        array $payload,
    ): void {
        // Intentionally does nothing.
    }
}
