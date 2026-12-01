<?php

/*
 * Phase B §2 session/installation lifecycle regression tests.
 * Covers: single-session revoke detaches only that device; global sign-out detaches all;
 * a device detached before delivery is not sent an app-user-targeted notification; and the
 * installations.app_session_id FK nulls automatically when the session row is deleted.
 *
 * Fixtures use real AppUser / AppSession rows so PostgreSQL enforces the installations foreign keys.
 */

use App\Jobs\SendPushNotificationJob;
use App\Models\Notification;
use App\Models\NotificationDelivery;
use App\Services\Push\PushDeliveryStatus;
use App\Services\Push\PushService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Apps\app\Models\Installation;
use Modules\Apps\app\Services\InstallationService;

use function Pest\Laravel\assertDatabaseHas;

uses(RefreshDatabase::class);

/** @return array{0: App, 1: AppUser} */
function slcAppUser(): array
{
    $app = App::factory()->create();
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);

    return [$app, $appUser];
}

function slcSession(App $app, AppUser $appUser): AppSession
{
    return AppSession::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
        'expires_at' => now()->addDay(),
    ]);
}

it('single-session revoke detaches only that session\'s device, not the user\'s others', function () {
    [$app, $user] = slcAppUser();
    $s1 = slcSession($app, $user);
    $s2 = slcSession($app, $user);
    $svc = app(InstallationService::class);
    // Two devices for the user, registered in different sessions.
    $svc->register($app, ['device_token' => 'dev-a', 'device_type' => 'ios'], $user->id, $s1->id);
    $svc->register($app, ['device_token' => 'dev-b', 'device_type' => 'android'], $user->id, $s2->id);

    $detached = $svc->detachSessionDevices($app->id, $s1->id);

    expect($detached)->toBe(1);
    assertDatabaseHas('installations', ['device_token' => 'dev-a', 'app_user_id' => null, 'app_session_id' => null]);
    assertDatabaseHas('installations', ['device_token' => 'dev-b', 'app_user_id' => $user->id]); // untouched
});

it('global sign-out detaches all of the user\'s devices', function () {
    [$app, $user] = slcAppUser();
    $s1 = slcSession($app, $user);
    $s2 = slcSession($app, $user);
    $svc = app(InstallationService::class);
    $svc->register($app, ['device_token' => 'd1', 'device_type' => 'ios'], $user->id, $s1->id);
    $svc->register($app, ['device_token' => 'd2', 'device_type' => 'android'], $user->id, $s2->id);

    expect($svc->detachAppUserDevices($app, $user->id))->toBe(2)
        ->and(Installation::where('app_user_id', $user->id)->count())->toBe(0);
});

it('a device detached before delivery is not sent an app-user-targeted notification', function () {
    [$app, $user] = slcAppUser();
    // The device has been detached (logout/switch): its app_user_id no longer matches the target.
    $installation = Installation::factory()->create([
        'app_id' => $app->id, 'app_user_id' => null, 'device_token' => 'detached-dev', 'push_type' => 'fcm',
    ]);
    $notification = Notification::query()->create([
        'app_id' => $app->id, 'title' => 'T', 'body' => 'B',
        'target' => ['mode' => 'app_user', 'app_user_ids' => [$user->id]],
        'status' => PushDeliveryStatus::Queued->value,
    ]);
    $delivery = NotificationDelivery::query()->create([
        'notification_id' => $notification->id, 'app_id' => $app->id, 'installation_id' => $installation->id,
        'provider' => 'fcm', 'device_token' => (string) $installation->device_token,
        'status' => PushDeliveryStatus::Queued->value, 'attempts' => 0,
    ]);

    // The job revalidates the target before dispatch and cancels rather than delivering.
    (new SendPushNotificationJob($delivery->id))->handle(app(PushService::class));

    expect($delivery->fresh()->status)->toBe(PushDeliveryStatus::Cancelled->value);
});

it('nulls the session link automatically when the session row is deleted (FK nullOnDelete)', function () {
    [$app, $user] = slcAppUser();
    $session = slcSession($app, $user);
    $installation = Installation::factory()->create([
        'app_id' => $app->id, 'app_user_id' => $user->id, 'app_session_id' => $session->id, 'device_token' => 'fk-dev',
    ]);

    $session->delete();

    expect($installation->fresh()->app_session_id)->toBeNull()
        ->and(Installation::whereKey($installation->id)->exists())->toBeTrue(); // row survives, only the link clears
});
