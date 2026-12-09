<?php

namespace App\Contracts;

use DateTimeInterface;

/**
 * A generic transactional outbox for domain events. Core mutation services (e.g. RecordService)
 * call record() INSIDE the same DB transaction as the mutation, so the outbox row commits
 * atomically with the write — a rolled-back mutation leaves no event, and a committed mutation
 * always has its event row. The concrete binding is Null when webhooks are unavailable, so Core
 * has no behavioural dependency on the Webhooks feature.
 *
 * Implementations MUST be idempotent on $eventId (a unique (app_id, event_id) key): the same
 * event id recorded twice (e.g. a retried transaction closure) yields a single outbox row.
 */
interface DomainEventOutbox
{
    /**
     * @param string               $eventId      stable ULID minted once per write (idempotency key)
     * @param string               $type         event type string, e.g. "record.created"
     * @param int                  $appId        owning application id
     * @param string               $resourceType e.g. "record"
     * @param int|string           $resourceId   the mutated resource's id
     * @param int|null             $collectionId collection scope where applicable
     * @param DateTimeInterface    $occurredAt   when the mutation committed (UTC)
     * @param array<string,mixed>  $payload      allowlisted, metadata-first event data (no secrets/full models)
     */
    public function record(
        string $eventId,
        string $type,
        int $appId,
        string $resourceType,
        int|string $resourceId,
        ?int $collectionId,
        DateTimeInterface $occurredAt,
        array $payload,
    ): void;
}
