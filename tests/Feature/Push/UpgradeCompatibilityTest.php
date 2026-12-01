<?php

/*
 * Core 1.2.0 -> 1.3.0 upgrade COMPATIBILITY qualification (additive-safety invariants).
 *
 * Scope note: the single focused PHP 8.4 x PostgreSQL 16 backend cell runs tests/Unit + tests/Feature
 * under RefreshDatabase against the shared `testing` database; it does NOT provision the disposable-DB
 * harness (DB_DISPOSABLE_TOKEN) that a destructive migrate:fresh/rollback replay requires. The literal
 * 1.2.0->1.3.0 migration REPLAY therefore belongs to the Compatibility suite (db-focus job) and is
 * reported as a Batch D infrastructure item. What IS proven here, on real PostgreSQL, is that the
 * 1.3.0 Push migrations are purely additive and that pre-upgrade (1.2.0-shaped) data stays valid:
 *   - installations gained a NULLABLE app_session_id (a 1.2.0 row, which had none, remains valid);
 *   - the new Push tables exist and are empty (no notifications/providers created by the upgrade);
 *   - no provider is silently enabled, so an upgraded app keeps the previous disabled-Push behaviour;
 *   - existing app-user authentication still issues sessions;
 *   - a pre-existing device can be forward-linked to a session without data loss.
 */

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Apps\app\Models\Installation;
use Modules\Apps\app\Services\AppAuthService;
use Modules\Apps\app\Services\InstallationService;

uses(RefreshDatabase::class);

it('keeps the new Push schema additive: nullable session link and empty new tables', function () {
    expect(Schema::hasTable('push_provider_configs'))->toBeTrue()
        ->and(Schema::hasTable('notifications'))->toBeTrue()
        ->and(Schema::hasTable('notification_deliveries'))->toBeTrue()
        ->and(Schema::hasColumn('installations', 'app_session_id'))->toBeTrue();

    // The upgrade creates no provider config and no notification (Push stays off until configured).
    expect(\App\Models\PushProviderConfig::count())->toBe(0)
        ->and(\App\Models\Notification::count())->toBe(0);
});

it('leaves a pre-upgrade (1.2.0-shaped) installation valid and unlinked', function () {
    $app = App::factory()->create();
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);
    // A 1.2.0 device row: bound to an app user but with NO session link (the column did not exist).
    $legacy = Installation::factory()->create([
        'app_id' => $app->id, 'app_user_id' => $appUser->id, 'app_session_id' => null, 'device_token' => 'legacy-device',
    ]);

    $fresh = $legacy->fresh();
    expect($fresh->app_session_id)->toBeNull()
        ->and((int) $fresh->app_user_id)->toBe($appUser->id)
        ->and($fresh->device_token)->toBe('legacy-device');

    // Push is not silently enabled by the upgrade: the app has no enabled provider configuration,
    // so a send still fails closed (PushService::isAvailable() only reflects that provider
    // implementations are registered, which is always true, not that this app configured one).
    expect(\App\Models\PushProviderConfig::where('app_id', $app->id)->where('enabled', true)->exists())->toBeFalse();
});

it('lets a pre-upgrade device be forward-linked to a session without losing it', function () {
    $app = App::factory()->create();
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);
    Installation::factory()->create([
        'app_id' => $app->id, 'app_user_id' => $appUser->id, 'app_session_id' => null, 'device_token' => 'carryover',
    ]);
    $session = AppSession::factory()->create(['app_id' => $app->id, 'app_user_id' => $appUser->id, 'expires_at' => now()->addDay()]);

    // The same owner re-registers the same token in a new session: in-place refresh, no new row.
    $updated = app(InstallationService::class)->register(
        $app, ['device_token' => 'carryover', 'device_type' => 'ios'], $appUser->id, $session->id
    );

    expect((int) $updated->app_session_id)->toBe($session->id)
        ->and((int) $updated->app_user_id)->toBe($appUser->id)
        ->and(Installation::where('app_id', $app->id)->count())->toBe(1);
});

it('keeps existing authentication and API keys working after the upgrade', function () {
    $app = App::factory()->create();
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);
    AppKey::factory()->create(['app_id' => $app->id]);

    $result = app(AppAuthService::class)->createAuthSession($app, $appUser, ['device_name' => 'post-upgrade']);

    expect($result['session'])->not->toBeNull()
        ->and($result['session_token'])->toBeString()
        ->and(AppKey::where('app_id', $app->id)->count())->toBe(1);
});
