<?php

namespace App\Services\Webhooks\Outbox;

use App\Contracts\DomainEventOutbox;
use App\Models\WebhookEvent;
use App\Services\Webhooks\WebhookEventEnvelope;
use DateTimeInterface;

/**
 * The real transactional outbox: writes one webhook_events row per domain event. Core mutation
 * services call {@see record()} INSIDE their own DB::transaction closure, and because this does a
 * plain Eloquent write on the current connection, the row enlists in that same transaction — it
 * commits atomically with the mutation and vanishes with a rollback.
 *
 * Capture is idempotent on the (app_id, event_id) unique key: a retried transaction closure (or any
 * duplicate call for the same event id) resolves to the already-present row via firstOrCreate, so a
 * doubly-recorded event yields exactly one outbox row. When webhooks are unavailable the call is a
 * no-op, so Core carries no behavioural dependency on the feature even with this binding active.
 */
final class DatabaseWebhookOutbox implements DomainEventOutbox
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
        if (! config('mozia.webhooks.available')) {
            return;
        }

        // firstOrCreate is keyed on the (app_id, event_id) unique index: the first call inserts,
        // a duplicate call (retried closure) finds the existing row, and a concurrent insert that
        // trips the unique constraint is recovered as a find — exactly one row either way. The
        // write runs on the current connection, so it joins the caller's open transaction.
        WebhookEvent::query()->firstOrCreate(
            [
                'app_id' => $appId,
                'event_id' => $eventId,
            ],
            [
                'type' => $type,
                'schema_version' => WebhookEventEnvelope::SCHEMA_VERSION,
                'resource_type' => $resourceType,
                'resource_id' => (string) $resourceId,
                'collection_id' => $collectionId,
                'occurred_at' => $occurredAt,
                'payload' => $payload,
            ],
        );
    }
}
