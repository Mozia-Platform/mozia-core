<?php

/*
 * Phase B1 §2 correctness tests: idempotency bound to the request, and claim fencing so a stale
 * worker cannot overwrite a newer attempt.
 *
 * WRITTEN, NOT EXECUTED (static-checks-only phase). They exercise the public surface
 * (NotificationService, the reconciler command, the job's atomic claim) without real provider
 * delivery.
 */

use App\Exceptions\Push\IdempotencyConflictException;
use App\Jobs\SendPushNotificationJob;
use App\Models\Notification;
use App\Models\NotificationDelivery;
use App\Services\Push\NotificationService;
use App\Services\Push\PushDeliveryStatus;
use App\Services\Push\PushPayload;
use App\Services\Push\PushProviderConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\Installation;

uses(RefreshDatabase::class);

function configureFcm(App $app): void
{
    $svc = app(PushProviderConfigService::class);
    $config = $svc->put($app, 'fcm', 'production',
        ['client_email' => 'svc@x.iam.gserviceaccount.com', 'private_key' => "-----BEGIN PRIVATE KEY-----\nfake\n-----END PRIVATE KEY-----"],
        ['project_id' => 'proj-1']);
    $svc->setEnabled($config, true);
}

function makeInstallation(App $app, ?int $appUserId = null): Installation
{
    return Installation::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUserId,
        'device_token' => 'tok_'.fake()->unique()->uuid(),
        'device_type' => 'android',
        'push_type' => 'fcm',
    ]);
}

it('replays an identical request with the same idempotency key (same notification)', function () {
    Queue::fake();
    $app = App::factory()->create();
    configureFcm($app);
    makeInstallation($app);

    $svc = app(NotificationService::class);
    $payload = new PushPayload('Hi', 'There', ['k' => 'v']);
    $target = ['mode' => 'all'];

    $first = $svc->create($app, $payload, $target, idempotencyKey: 'key-1');
    $again = $svc->create($app, new PushPayload('Hi', 'There', ['k' => 'v']), ['mode' => 'all'], idempotencyKey: 'key-1');

    expect($again->id)->toBe($first->id)
        ->and(Notification::where('app_id', $app->id)->count())->toBe(1);
});

it('treats data/target key order as the same request (normalized fingerprint)', function () {
    Queue::fake();
    $app = App::factory()->create();
    configureFcm($app);
    makeInstallation($app);
    $svc = app(NotificationService::class);

    $a = $svc->create($app, new PushPayload('T', 'B', ['x' => 1, 'y' => 2]),
        ['mode' => 'installation', 'installation_ids' => [2, 1]], idempotencyKey: 'k');
    $b = $svc->create($app, new PushPayload('T', 'B', ['y' => 2, 'x' => 1]),
        ['mode' => 'installation', 'installation_ids' => [1, 2]], idempotencyKey: 'k');

    expect($b->id)->toBe($a->id);
});

it('rejects a reused key with a different payload (409 conflict, not a silent return)', function () {
    Queue::fake();
    $app = App::factory()->create();
    configureFcm($app);
    makeInstallation($app);
    $svc = app(NotificationService::class);

    $svc->create($app, new PushPayload('Title A', 'Body', []), ['mode' => 'all'], idempotencyKey: 'dup');

    expect(fn () => $svc->create($app, new PushPayload('Title B', 'Body', []), ['mode' => 'all'], idempotencyKey: 'dup'))
        ->toThrow(IdempotencyConflictException::class);
});

it('does not disturb a freshly in-flight (Processing) delivery', function () {
    $app = App::factory()->create();
    $installation = makeInstallation($app);
    $notification = Notification::query()->create([
        'app_id' => $app->id, 'title' => 'T', 'body' => 'B', 'target' => ['mode' => 'all'],
        'status' => PushDeliveryStatus::Queued->value,
    ]);
    $delivery = NotificationDelivery::query()->create([
        'notification_id' => $notification->id, 'app_id' => $app->id, 'installation_id' => $installation->id,
        'provider' => 'fcm', 'device_token' => (string) $installation->device_token,
        'status' => PushDeliveryStatus::Processing->value, 'attempts' => 1,
        'claimed_at' => now(), 'claimed_by' => 'other-live-worker',
    ]);

    // A duplicate/stale dispatch must not steal a live claim or overwrite its state.
    (new SendPushNotificationJob($delivery->id))->handle(app(\App\Services\Push\PushService::class));

    $fresh = $delivery->fresh();
    expect($fresh->claimed_by)->toBe('other-live-worker')
        ->and($fresh->status)->toBe(PushDeliveryStatus::Processing->value);
});

it('recovers a stale Processing delivery but never a terminal one', function () {
    Queue::fake();
    $app = App::factory()->create();
    $installation = makeInstallation($app);
    $notification = Notification::query()->create([
        'app_id' => $app->id, 'title' => 'T', 'body' => 'B', 'target' => ['mode' => 'all'],
        'status' => PushDeliveryStatus::Queued->value,
    ]);

    // Stale in-flight (dead worker): claimed long ago.
    $stale = NotificationDelivery::query()->create([
        'notification_id' => $notification->id, 'app_id' => $app->id, 'installation_id' => $installation->id,
        'provider' => 'fcm', 'device_token' => 'a', 'status' => PushDeliveryStatus::Processing->value,
        'attempts' => 1, 'claimed_at' => now()->subHour(), 'claimed_by' => 'dead',
    ]);
    // Terminal: must be ignored by the reconciler.
    NotificationDelivery::query()->create([
        'notification_id' => $notification->id, 'app_id' => $app->id, 'installation_id' => $installation->id,
        'provider' => 'fcm', 'device_token' => 'b', 'status' => PushDeliveryStatus::ProviderAccepted->value,
        'attempts' => 1,
    ]);

    $this->artisan('mozia:push-dispatch')->assertExitCode(0);

    Queue::assertPushed(SendPushNotificationJob::class, 1);
    Queue::assertPushed(fn (SendPushNotificationJob $job): bool => $job->deliveryId === $stale->id);
});
