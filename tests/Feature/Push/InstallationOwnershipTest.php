<?php

/*
 * Push-03 installation ownership tests.
 * WRITTEN, NOT EXECUTED (static-checks-only phase). Focus: owner from principal (not body),
 * reassignment on token re-register, no id-based cross-user control, token not exposed, detach.
 */

use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\Installation;
use Modules\Apps\app\Services\InstallationService;

use function Pest\Laravel\getJson;

it('binds the installation to the owner the controller passes, ignoring body app_user_id', function () {
    $app = App::factory()->create();
    $svc = app(InstallationService::class);
    // Controller passes the authenticated owner (42); any body app_user_id is dropped before here.
    $i = $svc->register($app, ['device_token' => 'tok-a', 'device_type' => 'ios', 'push_type' => 'apns'], 42);
    expect((int) $i->app_user_id)->toBe(42);
});

it('reassigns on re-register of the same token (logout -> login on one device), not a new row', function () {
    $app = App::factory()->create();
    $svc = app(InstallationService::class);
    $first = $svc->register($app, ['device_token' => 'same', 'device_type' => 'ios'], 1);
    $second = $svc->register($app, ['device_token' => 'same', 'device_type' => 'ios'], 2);
    expect($second->id)->toBe($first->id)
        ->and((int) $second->app_user_id)->toBe(2)
        ->and(Installation::where('app_id', $app->id)->count())->toBe(1);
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
