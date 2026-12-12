<?php

namespace App\Enums;

/**
 * The webhook event types wired to committed Core mutation paths in 1.4.0.
 *
 * Only record lifecycle events are emitted this release: all three funnel through the single
 * RecordService mutation service, so each write produces exactly one event. Do not add a case
 * here unless its event is actually dispatched from a committed mutation path with a safe,
 * allowlisted payload — the Dashboard and the subscription validator advertise only these.
 */
enum WebhookEventType: string
{
    case RecordCreated = 'record.created';
    case RecordUpdated = 'record.updated';
    case RecordDeleted = 'record.deleted';

    /** Record events support optional per-collection scoping on a subscription. */
    public function isRecordEvent(): bool
    {
        return match ($this) {
            self::RecordCreated, self::RecordUpdated, self::RecordDeleted => true,
        };
    }

    public function resourceType(): string
    {
        return 'record';
    }

    /** @return list<string> the event-type strings a subscription may select. */
    public static function values(): array
    {
        return array_map(static fn (self $c): string => $c->value, self::cases());
    }

    public static function tryFromString(?string $value): ?self
    {
        return $value === null ? null : self::tryFrom($value);
    }
}
