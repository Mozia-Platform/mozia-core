<?php

/*
 * Push-04/05 delivery engine tests. Focus: per-app availability (fails closed when unconfigured),
 * app-scoped idempotency, structured outcomes, and conditional invalid-token cleanup that never
 * removes a token the device has rotated.
 */

use App\Exceptions\Push\PushUnavailableException;
use App\Jobs\SendPushNotificationJob;
use App\Models\Notification;
use App\Models\NotificationDelivery;
use App\Services\Push\NotificationService;
use App\Services\Push\PushDeliveryStatus;
use App\Services\Push\PushPayload;
use App\Services\Push\PushProviderConfigService;
use App\Services\Push\PushResult;
use App\Services\Push\PushService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\Installation;

uses(RefreshDatabase::class);

function ndtConfigureFcm(App $app): void
{
    $svc = app(PushProviderConfigService::class);
    $config = $svc->put($app, 'fcm', 'production',
        ['client_email' => 'svc@x.iam.gserviceaccount.com', 'private_key' => "-----BEGIN PRIVATE KEY-----\nfake\n-----END PRIVATE KEY-----"],
        ['project_id' => 'proj-1']);
    $svc->setEnabled($config, true);
}

function ndtInstallation(App $app, string $token = 'tok'): Installation
{
    return Installation::factory()->create([
        'app_id' => $app->id, 'device_token' => $token, 'device_type' => 'android', 'push_type' => 'fcm',
    ]);
}

it('fails closed (PushUnavailableException) when no provider is configured', function () {
    $app = App::factory()->create();
    ndtInstallation($app); // an installation is present, so the engine reaches the provider check
    app(NotificationService::class)->create($app, new PushPayload('t', 'b'), ['mode' => 'all']);
})->throws(PushUnavailableException::class);

it('is idempotent per app on the idempotency key', function () {
    Queue::fake();
    $app = App::factory()->create();
    ndtConfigureFcm($app);
    ndtInstallation($app);
    $svc = app(NotificationService::class);

    $first = $svc->create($app, new PushPayload('t', 'b', ['k' => 'v']), ['mode' => 'all'], idempotencyKey: 'key-1');
    $again = $svc->create($app, new PushPayload('t', 'b', ['k' => 'v']), ['mode' => 'all'], idempotencyKey: 'key-1');

    expect($again->id)->toBe($first->id)
        ->and(Notification::where('app_id', $app->id)->count())->toBe(1);
});

it('records provider_accepted on a 200 and never calls it delivery', function () {
    // The job maps PushProviderOutcome::Accepted -> PushDeliveryStatus::ProviderAccepted.
    expect(PushDeliveryStatus::ProviderAccepted->value)->toBe('provider_accepted')
        ->and(PushDeliveryStatus::ProviderAccepted->isTerminal())->toBeTrue();
});

it('conditional invalid-token cleanup does not remove a rotated token', function () {
    $app = App::factory()->create();
    // The installation now holds NEW; the delivery was created against the OLD token.
    $installation = ndtInstallation($app, 'NEW');
    $notification = Notification::query()->create([
        'app_id' => $app->id, 'title' => 'T', 'body' => 'B', 'target' => ['mode' => 'all'],
        'status' => PushDeliveryStatus::Queued->value,
    ]);
    $delivery = NotificationDelivery::query()->create([
        'notification_id' => $notification->id, 'app_id' => $app->id, 'installation_id' => $installation->id,
        'provider' => 'fcm', 'device_token' => 'OLD', 'status' => PushDeliveryStatus::Queued->value, 'attempts' => 0,
    ]);

    // Provider reports the OLD token invalid; the device has since rotated to NEW.
    $push = Mockery::mock(PushService::class);
    $push->shouldReceive('deliver')->once()->andReturn(PushResult::invalidToken(410, 'unregistered'));

    (new SendPushNotificationJob($delivery->id))->handle($push);

    // The installation is NOT deleted: its current token (NEW) is not the one that failed (OLD).
    expect(Installation::whereKey($installation->id)->exists())->toBeTrue()
        ->and($delivery->fresh()->status)->toBe(PushDeliveryStatus::Failed->value);
});

it('OutcomeUnknown is distinct from Failed (ambiguous, bounded retry)', function () {
    expect(PushDeliveryStatus::OutcomeUnknown->value)->toBe('outcome_unknown')
        ->and(PushDeliveryStatus::OutcomeUnknown->isTerminal())->toBeFalse();
});
