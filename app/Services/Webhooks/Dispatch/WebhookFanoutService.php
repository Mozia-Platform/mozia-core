<?php

namespace App\Services\Webhooks\Dispatch;

use App\Models\WebhookDelivery;
use App\Models\WebhookEvent;
use App\Models\WebhookSubscription;
use App\Services\Webhooks\WebhookDeliveryStatus;

/**
 * Fans one captured outbox event out to the subscriptions that want it, creating one
 * webhook_deliveries row per eligible subscription. Eligibility is decided in PHP, not in SQL: we
 * load the app's enabled, non-soft-deleted subscriptions and ask each whether it subscribes to this
 * event (type membership in its events array, plus the optional per-collection scope). This keeps
 * the query portable — no engine JSON operators — and puts the matching rule in one place
 * ({@see WebhookSubscription::subscribesTo()}).
 *
 * Fan-out is idempotent: each delivery is created via firstOrCreate on the
 * (webhook_event_id, subscription_id) unique key, so re-running on the same event (a replayed
 * dispatcher, a recovered claim) never produces a duplicate delivery. Only the rows actually
 * created by this call are returned, so the dispatcher enqueues a job exactly once per new delivery;
 * pre-existing deliveries are driven by the reconciler's due-redispatch path instead.
 */
final class WebhookFanoutService
{
    /**
     * @return list<int> ids of the deliveries newly created by this call (empty on a pure re-run).
     */
    public function fanOut(WebhookEvent $event): array
    {
        $subscriptions = WebhookSubscription::query()
            ->where('app_id', $event->app_id)
            ->where('enabled', true)
            ->get()
            ->filter(fn (WebhookSubscription $subscription): bool => $subscription->subscribesTo($event->type, $event->collection_id));

        $created = [];

        foreach ($subscriptions as $subscription) {
            $delivery = WebhookDelivery::query()->firstOrCreate(
                [
                    'webhook_event_id' => $event->id,
                    'subscription_id' => $subscription->id,
                ],
                [
                    'app_id' => $event->app_id,
                    'event_id' => $event->event_id,
                    // Snapshot the destination under the subscription config trusted at fan-out; a
                    // later url change cannot redirect this already-queued delivery (§18.12).
                    'target_url' => $subscription->url,
                    'status' => WebhookDeliveryStatus::Queued->value,
                    'attempts' => 0,
                    'next_attempt_at' => now(),
                ],
            );

            if ($delivery->wasRecentlyCreated) {
                $created[] = (int) $delivery->id;
            }
        }

        return $created;
    }
}
