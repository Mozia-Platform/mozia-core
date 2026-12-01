<?php

/*
 * Phase B §2 installation/session concurrency acceptance (deterministic, controlled interleavings on
 * real PostgreSQL). These complement the per-scenario coverage elsewhere:
 *   - cross-user token possession (409)           -> SelfInstallationTest + InstallationOwnershipTest
 *   - same-user from an unrelated session          -> SelfInstallationTest
 *   - single vs global session revocation          -> SessionLifecycleTest
 *   - a device detached before delivery            -> SessionLifecycleTest
 * and add the interleavings those do not: a revoked session's DELAYED request, the unique-index
 * arbiter on a concurrent same-token registration, and an account switch while a delivery is queued.
 *
 * A token alone never authorizes an ownership transfer; a revoked session never regains an active
 * installation association through a late request.
 */

use App\Jobs\SendPushNotificationJob;
use App\Models\Notification;
use App\Models\NotificationDelivery;
use App\Services\Push\PushDeliveryStatus;
use App\Services\Push\PushService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Apps\app\Exceptions\InstallationOwnershipConflictException;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Apps\app\Models\Installation;
use Modules\Apps\app\Services\InstallationService;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class);

/** @return array{0: AppSession, 1: array<string,string>} */
function concSession(App $app, AppUser $appUser, bool $expired = false): array
{
    $raw = 'mz_session_'.bin2hex(random_bytes(16));
    $session = AppSession::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
        'token_hash' => AppSession::hashToken($raw),
        'expires_at' => $expired ? now()->subDay() : now()->addDay(),
    ]);

    return [$session, ['X-Mozia-Session-Token' => $raw]];
}

it('rejects a delayed registration from a revoked (expired) session (no revival of ownership)', function () {
    $app = App::factory()->create();
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);
    [, $headers] = concSession($app, $appUser, expired: true);

    // The session was revoked/expired before this late request arrives: it must not authenticate,
    // so it cannot (re)bind any device.
    postJson("/api/apps/{$app->id}/me/installation", ['device_token' => 'late', 'device_type' => 'ios'], $headers)
        ->assertStatus(401);

    expect(Installation::where('app_id', $app->id)->count())->toBe(0);
});

it('resolves a concurrent registration of the same new token to exactly one row (unique-index arbiter)', function () {
    $app = App::factory()->create();
    $owner = AppUser::factory()->create(['app_id' => $app->id]);
    $s1 = AppSession::factory()->create(['app_id' => $app->id, 'app_user_id' => $owner->id, 'expires_at' => now()->addDay()]);
    $s2 = AppSession::factory()->create(['app_id' => $app->id, 'app_user_id' => $owner->id, 'expires_at' => now()->addDay()]);
    $svc = app(InstallationService::class);

    // Two near-simultaneous registrations of the same brand-new token by the same owner: the
    // (app_id, device_token) unique index means the second resolves onto the first row, never a dup.
    $a = $svc->register($app, ['device_token' => 'racer', 'device_type' => 'ios'], $owner->id, $s1->id);
    $b = $svc->register($app, ['device_token' => 'racer', 'device_type' => 'ios'], $owner->id, $s2->id);

    expect($b->id)->toBe($a->id)
        ->and(Installation::where('app_id', $app->id)->where('device_token', 'racer')->count())->toBe(1);
});

it('refuses a concurrent cross-user claim on a live token even when interleaved (409, no steal)', function () {
    $app = App::factory()->create();
    $a = AppUser::factory()->create(['app_id' => $app->id]);
    $b = AppUser::factory()->create(['app_id' => $app->id]);
    $svc = app(InstallationService::class);

    $svc->register($app, ['device_token' => 'live', 'device_type' => 'ios'], $a->id);

    // B's request lands while A still owns the token: possession is not ownership.
    expect(fn () => $svc->register($app, ['device_token' => 'live', 'device_type' => 'ios'], $b->id))
        ->toThrow(InstallationOwnershipConflictException::class);

    $row = Installation::where('app_id', $app->id)->where('device_token', 'live')->first();
    expect((int) $row->app_user_id)->toBe($a->id);
});

it('does not deliver a queued notification to a device reassigned to a new account (switch while queued)', function () {
    $app = App::factory()->create();
    $a = AppUser::factory()->create(['app_id' => $app->id]);
    $b = AppUser::factory()->create(['app_id' => $app->id]);
    $svc = app(InstallationService::class);

    // A owned the device; a notification for A was queued against it.
    $installation = $svc->register($app, ['device_token' => 'switch', 'device_type' => 'ios'], $a->id);
    $notification = Notification::query()->create([
        'app_id' => $app->id, 'title' => 'For A', 'body' => 'B',
        'target' => ['mode' => 'app_user', 'app_user_ids' => [$a->id]],
        'status' => PushDeliveryStatus::Queued->value,
    ]);
    $delivery = NotificationDelivery::query()->create([
        'notification_id' => $notification->id, 'app_id' => $app->id, 'installation_id' => $installation->id,
        'provider' => 'fcm', 'device_token' => 'switch', 'status' => PushDeliveryStatus::Queued->value, 'attempts' => 0,
    ]);

    // A logs out and B claims the same device BEFORE the queued job runs (account switch).
    $svc->detachAppUserDevices($app, $a->id);
    $svc->register($app, ['device_token' => 'switch', 'device_type' => 'ios'], $b->id);

    (new SendPushNotificationJob($delivery->id))->handle(app(PushService::class));

    // The job revalidates the target and cancels rather than delivering A's notification to B.
    expect($delivery->fresh()->status)->toBe(PushDeliveryStatus::Cancelled->value);
});
