<?php

namespace App\Services\Webhooks;

use App\Models\WebhookEvent;

/**
 * Builds the versioned event envelope that is the exact JSON body delivered to and signed for a
 * subscriber. This is the shared, frozen wire contract between the outbox writer and the delivery
 * worker. The body is serialized once per delivery and that exact byte string is what the
 * signature binds (see WebhookSigner) — callers must sign the SAME bytes they send.
 *
 * Payload is metadata-first and allowlisted: it never carries full models, record bodies,
 * credentials, hidden fields or private URLs. A deleted-resource event carries no prior data.
 */
final class WebhookEventEnvelope
{
    public const SCHEMA_VERSION = 1;

    /**
     * @return array<string,mixed>
     */
    public function toArray(WebhookEvent $event): array
    {
        $resource = [
            'type' => $event->resource_type,
            'id' => $event->resource_id,
        ];

        if ($event->collection_id !== null) {
            $resource['collection_id'] = $event->collection_id;
        }

        return [
            'id' => $event->event_id,
            'type' => $event->type,
            'schema_version' => (int) ($event->schema_version ?: self::SCHEMA_VERSION),
            'occurred_at' => optional($event->occurred_at)->clone()?->utc()->format('Y-m-d\TH:i:s.u\Z'),
            'application_id' => $event->app_id,
            'resource' => $resource,
            'data' => (array) ($event->payload ?? []),
        ];
    }

    /**
     * The canonical byte string to send and sign. JSON without escaped slashes/unicode so the
     * bytes are stable and readable; the receiver signs over the raw body it receives.
     */
    public function toJson(WebhookEvent $event): string
    {
        return json_encode(
            $this->toArray($event),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );
    }
}
