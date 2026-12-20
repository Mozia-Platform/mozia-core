<?php

/*
 * Seeder for scripts/perf/concurrent-workers.sh, executed through the framework via:
 *   php artisan tinker scripts/perf/webhook-seed.php
 * Creates (or reuses) one enabled WebhookSubscription pointed at the local receiver, then creates
 * SK_SEED_N Queued WebhookDelivery rows (each with its own WebhookEvent) and dispatches one real
 * SendWebhookDeliveryJob per delivery onto the configured (database) queue. Prints a machine-readable
 * SUBID=.. DISPATCHED=.. line the shell parses. It uses only PUBLIC models/jobs — no app/ code change.
 */

use App\Jobs\SendWebhookDeliveryJob;
use App\Models\WebhookDelivery;
use App\Models\WebhookEvent;
use App\Models\WebhookSubscription;
use App\Services\Webhooks\WebhookDeliveryStatus;
use Illuminate\Support\Str;
use Modules\Apps\app\Models\App;

$n = max(1, (int) (getenv('SK_SEED_N') ?: 20));
$url = getenv('SK_SUB_URL') ?: 'http://127.0.0.1:8099/hook';
$subId = getenv('SK_SUB_ID') ?: '';

if ($subId !== '') {
    $subscription = WebhookSubscription::findOrFail((int) $subId);
} else {
    $app = App::factory()->create();
    $subscription = WebhookSubscription::create([
        'app_id' => $app->id,
        'name' => 'sk-perf',
        'url' => $url,
        'events' => ['record.created'],
        'collection_id' => null,
        'enabled' => true,
        'signing_secret' => ['secret' => str_repeat('ab', 32)],
        'secret_version' => 1,
    ]);
}

$ids = [];
for ($i = 0; $i < $n; $i++) {
    $event = WebhookEvent::create([
        'event_id' => (string) Str::ulid(),
        'app_id' => $subscription->app_id,
        'type' => 'record.created',
        'schema_version' => 1,
        'resource_type' => 'record',
        'resource_id' => (string) random_int(1, 1_000_000),
        'collection_id' => null,
        'occurred_at' => now(),
        'dispatched_at' => now(),
        'payload' => [],
    ]);
    $delivery = WebhookDelivery::create([
        'webhook_event_id' => $event->id,
        'subscription_id' => $subscription->id,
        'app_id' => $subscription->app_id,
        'event_id' => $event->event_id,
        'status' => WebhookDeliveryStatus::Queued->value,
        'attempts' => 0,
        'next_attempt_at' => now(),
    ]);
    $ids[] = $delivery->id;
}

foreach ($ids as $id) {
    SendWebhookDeliveryJob::dispatch($id);
}

fwrite(STDERR, 'SUBID='.$subscription->id.' DISPATCHED='.count($ids)."\n");
echo 'SUBID='.$subscription->id.' DISPATCHED='.count($ids)."\n";
