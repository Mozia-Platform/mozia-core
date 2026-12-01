<?php

/*
 * Push-03 installation ownership tests + B3 ownership correction.
 * WRITTEN, NOT EXECUTED (static-checks-only phase). Focus: owner from principal (not body),
 * token-possession is NOT ownership (no cross-user reassignment), proper logout→reclaim,
 * privileged reassignment, auth survives a device conflict, token not exposed, detach.
 */

use Modules\Apps\app\Exceptions\InstallationOwnershipConflictException;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppUser;
use Modules\Apps\app\Models\Installation;
use Modules\Apps\app\Services\AppAuthService;
use Modules\Apps\app\Services\InstallationService;

use function Pest\Laravel\getJson;

it('binds the installation to the owner the controller passes, ignoring body app_user_id', function () {
    $app = App::factory()->create();
    $svc = app(InstallationService::class);
    // Controller passes the authenticated owner (42); any body app_user_id is dropped before here.
    $i = $svc->register($app, ['device_token' => 'tok-a', 'device_type' => 'ios', 'push_type' => 'apns'], 42);
    expect((int) $i->app_user_id)->toBe(42);
});

it('refuses to reassign a live owner\'s token by possession (B3: token is not ownership)', function () {
    $app = App::factory()->create();
    $svc = app(InstallationService::class);
    $first = $svc->register($app, ['device_token' => 'same', 'device_type' => 'ios'], 1);

    expect(fn () => $svc->register($app, ['device_token' => 'same', 'device_type' => 'ios'], 2))
        ->toThrow(InstallationOwnershipConflictException::class);

    $row = Installation::where('app_id', $app->id)->where('device_token', 'same')->first();
    expect($row->id)->toBe($first->id)
        ->and((int) $row->app_user_id)->toBe(1) // untouched
        ->and(Installation::where('app_id', $app->id)->count())->toBe(1);
});

it('reclaims the same token for a new owner after proper logout (detach -> re-register)', function () {
    $app = App::factory()->create();
    $svc = app(InstallationService::class);
    $first = $svc->register($app, ['device_token' => 'same', 'device_type' => 'ios'], 1);

    // Proper logout detaches the device (owner cleared); the token is now unowned.
    $svc->detachAppUserDevices($app, 1);

    $second = $svc->register($app, ['device_token' => 'same', 'device_type' => 'ios'], 2);
    expect($second->id)->toBe($first->id)
        ->and((int) $second->app_user_id)->toBe(2)
        ->and(Installation::where('app_id', $app->id)->count())->toBe(1);
});

it('allows a self re-register (same owner) to refresh in place without a new row', function () {
    $app = App::factory()->create();
    $svc = app(InstallationService::class);
    $first = $svc->register($app, ['device_token' => 'same', 'device_type' => 'ios'], 5, 10);
    $again = $svc->register($app, ['device_token' => 'same', 'device_type' => 'android'], 5, 11);
    expect($again->id)->toBe($first->id)
        ->and((int) $again->app_user_id)->toBe(5)
        ->and((int) $again->app_session_id)->toBe(11)
        ->and($again->device_type)->toBe('android')
        ->and(Installation::where('app_id', $app->id)->count())->toBe(1);
});

it('reclaims an unowned (detached) token for the caller', function () {
    $app = App::factory()->create();
    $svc = app(InstallationService::class);
    Installation::factory()->create([
        'app_id' => $app->id, 'device_token' => 'detached', 'app_user_id' => null, 'app_session_id' => null,
    ]);
    $row = $svc->register($app, ['device_token' => 'detached', 'device_type' => 'ios'], 9, 1);
    expect((int) $row->app_user_id)->toBe(9)
        ->and(Installation::where('app_id', $app->id)->count())->toBe(1);
});

it('permits a privileged operator to reassign a device explicitly (allowOwnerReassignment)', function () {
    $app = App::factory()->create();
    $svc = app(InstallationService::class);
    $svc->register($app, ['device_token' => 'tok', 'device_type' => 'ios'], 1);
    $row = $svc->register($app, ['device_token' => 'tok', 'device_type' => 'ios'], 2, null, allowOwnerReassignment: true);
    expect((int) $row->app_user_id)->toBe(2)
        ->and(Installation::where('app_id', $app->id)->count())->toBe(1);
});

it('keeps login/signup authentication intact when the device token belongs to another live user', function () {
    $app = App::factory()->create();
    $a = AppUser::factory()->create(['app_id' => $app->id]);
    $b = AppUser::factory()->create(['app_id' => $app->id]);

    // A's device token is live (A has not logged out).
    app(InstallationService::class)->register($app, ['device_token' => 'shared-device', 'device_type' => 'ios'], $a->id, 1);

    // B signs in on the same physical device: auth succeeds, session issued, installation not bound.
    $result = app(AppAuthService::class)->createAuthSession($app, $b, [
        'device_name' => 'shared-device', 'push_type' => 'apns',
    ]);

    expect($result['session'])->not->toBeNull()
        ->and($result['session_token'])->toBeString()
        ->and($result['installation'])->toBeNull();

    $row = Installation::where('app_id', $app->id)->where('device_token', 'shared-device')->first();
    expect((int) $row->app_user_id)->toBe($a->id); // never stolen
});

it('detaches an app user\'s devices on logout', function () {
    $app = App::factory()->create();
    $svc = app(InstallationService::class);
    $svc->register($app, ['device_token' => 'd1', 'device_type' => 'ios'], 7);
    $svc->register($app, ['device_token' => 'd2', 'device_type' => 'android'], 7);
    expect($svc->detachAppUserDevices($app, 7))->toBe(2)
        ->and(Installation::where('app_user_id', 7)->count())->toBe(0);
});

it('never exposes the full device token in a listing (only a suffix)', function () {
    $app = App::factory()->create();
    Installation::factory()->create(['app_id' => $app->id, 'device_token' => 'abcdef0123456789']);
    // An authorized listing (admin/key) still masks the token.
    $json = getJson("/api/apps/{$app->id}/installations")->json();
    $body = json_encode($json);
    expect($body)->not->toContain('abcdef0123456789')
        ->and($body)->toContain('456789'); // suffix only
})->skip('Requires an authenticated admin/key context fixture; asserted in integration.');
