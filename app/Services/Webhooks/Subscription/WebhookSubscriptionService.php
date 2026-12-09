<?php

namespace App\Services\Webhooks\Subscription;

use App\Jobs\SendWebhookDeliveryJob;
use App\Models\WebhookDelivery;
use App\Models\WebhookEvent;
use App\Models\WebhookSubscription;
use App\Services\Webhooks\Signing\WebhookSigner;
use App\Services\Webhooks\Transport\WebhookTransport;
use App\Services\Webhooks\WebhookDeliveryStatus;
use App\Services\Webhooks\WebhookEventEnvelope;
use App\Support\PrincipalDTO;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Modules\Apps\app\Models\App;

/**
 * Management operations on webhook subscriptions and their deliveries. The plaintext signing
 * secret is minted here and returned to the caller exactly once (create / rotate); it is never
 * read back from a subscription afterwards — it lives only as the encrypted `signing_secret` cast
 * and is surfaced to the delivery worker through {@see self::plaintextSecret()}.
 *
 * Destination URLs are validated through the SSRF-safe transport at configuration time; the
 * authoritative re-check still happens at connect time inside the delivery job.
 */
class WebhookSubscriptionService
{
    /**
     * The array key the encrypted-config cast stores the hex secret under. The delivery worker
     * reads it back with {@see self::plaintextSecret()} — keep the two in lockstep.
     */
    private const SECRET_KEY = 'secret';

    public function __construct(
        private readonly WebhookTransport $transport,
        private readonly WebhookSigner $signer,
    ) {}

    /**
     * Create a subscription and reveal its signing secret once.
     *
     * @param  array<string,mixed>  $data  Validated: url, events, optional name, collection_id, enabled.
     * @return array{subscription: WebhookSubscription, signing_secret: string}
     */
    public function create(App $app, array $data, ?PrincipalDTO $principal = null): array
    {
        $this->transport->assertDestinationAllowed($data['url']);

        $secret = $this->signer->generateSecret();

        $subscription = new WebhookSubscription;
        $subscription->app_id = $app->id;
        $subscription->name = $data['name'] ?? null;
        $subscription->url = $data['url'];
        $subscription->events = array_values($data['events']);
        $subscription->collection_id = $data['collection_id'] ?? null;
        $subscription->enabled = array_key_exists('enabled', $data) ? (bool) $data['enabled'] : true;
        $subscription->signing_secret = [self::SECRET_KEY => $secret];
        $subscription->secret_version = 1;
        $subscription->created_by_type = $this->provenanceType($principal);
        $subscription->created_by_id = $this->provenanceId($principal);
        $subscription->save();

        return ['subscription' => $subscription, 'signing_secret' => $secret];
    }

    /**
     * Update mutable fields. The secret is never touched here (use rotateSecret()).
     *
     * @param  array<string,mixed>  $data
     */
    public function update(WebhookSubscription $subscription, array $data): WebhookSubscription
    {
        if (array_key_exists('url', $data) && $data['url'] !== null) {
            $this->transport->assertDestinationAllowed($data['url']);
            $subscription->url = $data['url'];
        }

        if (array_key_exists('name', $data)) {
            $subscription->name = $data['name'];
        }

        if (array_key_exists('events', $data) && $data['events'] !== null) {
            $subscription->events = array_values($data['events']);
        }

        if (array_key_exists('collection_id', $data)) {
            $subscription->collection_id = $data['collection_id'];
        }

        if (array_key_exists('enabled', $data) && $data['enabled'] !== null) {
            $subscription->enabled = (bool) $data['enabled'];
        }

        $subscription->save();

        return $subscription;
    }

    public function enable(WebhookSubscription $subscription): WebhookSubscription
    {
        $subscription->enabled = true;
        $subscription->save();

        return $subscription;
    }

    public function disable(WebhookSubscription $subscription): WebhookSubscription
    {
        $subscription->enabled = false;
        $subscription->save();

        return $subscription;
    }

    /**
     * Mint a new signing secret, bump the version, and reveal the plaintext once.
     *
     * @return array{subscription: WebhookSubscription, signing_secret: string}
     */
    public function rotateSecret(WebhookSubscription $subscription): array
    {
        $secret = $this->signer->generateSecret();

        $subscription->signing_secret = [self::SECRET_KEY => $secret];
        $subscription->secret_version = (int) $subscription->secret_version + 1;
        $subscription->save();

        return ['subscription' => $subscription, 'signing_secret' => $secret];
    }

    public function delete(WebhookSubscription $subscription): void
    {
        $subscription->delete();
    }

    /**
     * Re-queue a single delivery for another attempt. Only a terminal, non-delivered delivery is
     * eligible — a delivered one is never re-sent, and an in-flight one is left to the worker. The
     * delivery is reset to Queued with next_attempt_at now and the delivery job is dispatched.
     */
    public function retryDelivery(WebhookDelivery $delivery): WebhookDelivery
    {
        if (! $this->isRetryable($delivery)) {
            return $delivery;
        }

        $delivery->status = WebhookDeliveryStatus::Queued;
        $delivery->next_attempt_at = Carbon::now();
        $delivery->claimed_at = null;
        $delivery->claimed_by = null;
        $delivery->save();

        SendWebhookDeliveryJob::dispatch($delivery->id);

        return $delivery;
    }

    /**
     * Whether a delivery may be manually retried: it must be in a terminal state other than
     * Delivered. In-flight (Queued / Processing / RetryPending) deliveries are not re-queued here.
     */
    public function isRetryable(WebhookDelivery $delivery): bool
    {
        $status = $delivery->status;

        return $status instanceof WebhookDeliveryStatus
            && $status->isTerminal()
            && $status !== WebhookDeliveryStatus::Delivered;
    }

    /**
     * Send a synthetic test delivery to a subscription: a self-contained event with a safe test
     * payload, persisted like any other event/delivery and handed to the SSRF-guarded delivery job.
     * No caller-supplied payload is ever sent, and nothing about the destination bypasses the
     * transport's validation.
     */
    public function testDelivery(App $app, WebhookSubscription $subscription): WebhookDelivery
    {
        $eventId = (string) Str::ulid();

        $event = new WebhookEvent;
        $event->event_id = $eventId;
        $event->app_id = $app->id;
        $event->type = 'webhook.test';
        $event->schema_version = WebhookEventEnvelope::SCHEMA_VERSION;
        $event->resource_type = 'webhook';
        $event->resource_id = (string) $subscription->id;
        $event->collection_id = null;
        $event->occurred_at = Carbon::now();
        $event->payload = ['test' => true];
        $event->dispatched_at = Carbon::now();
        $event->save();

        $delivery = new WebhookDelivery;
        $delivery->webhook_event_id = $event->id;
        $delivery->subscription_id = $subscription->id;
        $delivery->app_id = $app->id;
        $delivery->event_id = $eventId;
        $delivery->status = WebhookDeliveryStatus::Queued;
        $delivery->attempts = 0;
        $delivery->next_attempt_at = Carbon::now();
        $delivery->save();

        SendWebhookDeliveryJob::dispatch($delivery->id);

        return $delivery;
    }

    /**
     * The plaintext hex signing secret for a subscription, or null if none is stored. This is the
     * one read-back path, for the delivery worker to sign with — it is never exposed to any API
     * response, Inertia prop or log.
     */
    public static function plaintextSecret(WebhookSubscription $subscription): ?string
    {
        $stored = $subscription->signing_secret;

        if (is_array($stored) && isset($stored[self::SECRET_KEY]) && is_string($stored[self::SECRET_KEY])) {
            return $stored[self::SECRET_KEY];
        }

        return null;
    }

    private function provenanceType(?PrincipalDTO $principal): ?string
    {
        if ($principal === null) {
            return null;
        }

        return $principal->isKey() ? 'key' : ($principal->isDashboardUser() ? 'dashboard' : null);
    }

    private function provenanceId(?PrincipalDTO $principal): ?string
    {
        if ($principal?->isKey()) {
            return ((string) ($principal->appKey?->id ?? '')) ?: null;
        }

        if ($principal?->isDashboardUser()) {
            return ((string) ($principal->dashboardUserId ?? '')) ?: null;
        }

        return null;
    }
}
