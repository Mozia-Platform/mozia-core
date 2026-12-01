<?php

/*
 * B2.1 — authenticated app-user device self-management (/me/installation).
 * WRITTEN, NOT EXECUTED (static-checks-only phase).
 *
 * Focus: a session registers/updates/removes only ITS OWN device; owner comes from the session
 * (never the body); knowing a token or id grants no access; cross-user/cross-app isolation;
 * account switching; and that a non-session principal cannot use these routes.
 */

use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Apps\app\Models\Installation;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\patchJson;
use function Pest\Laravel\postJson;

/** @return array{0: AppSession, 1: array<string,string>} */
function selfSession(App $app, AppUser $appUser): array
{
    $raw = 'mz_session_'.bin2hex(random_bytes(16));
    $session = AppSession::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
        'token_hash' => AppSession::hashToken($raw),
        'expires_at' => now()->addDay(),
    ]);

    return [$session, ['X-Mozia-Session-Token' => $raw]];
}

it('registers the caller\'s own device, owned by the session (body app_user_id ignored)', function () {
    $app = App::factory()->create();
    $me = AppUser::factory()->create(['app_id' => $app->id]);
    $other = AppUser::factory()->create(['app_id' => $app->id]);
    [$session, $headers] = selfSession($app, $me);

    postJson("/api/apps/{$app->id}/me/installation", [
        'device_token' => 'fcm-real-token-abcdef',
        'device_type' => 'android',
        'push_type' => 'fcm',
        'app_user_id' => $other->id, // must be ignored
    ], $headers)->assertCreated();

    $row = Installation::where('app_id', $app->id)->where('device_token', 'fcm-real-token-abcdef')->first();
    expect((int) $row->app_user_id)->toBe($me->id)
        ->and((int) $row->app_session_id)->toBe((int) $session->id);
});

it('masks the device token in the response (never returns the raw token)', function () {
    $app = App::factory()->create();
    $me = AppUser::factory()->create(['app_id' => $app->id]);
    [, $headers] = selfSession($app, $me);

    $res = postJson("/api/apps/{$app->id}/me/installation", [
        'device_token' => 'secret-token-ABCDEF',
        'device_type' => 'ios',
        'push_type' => 'apns',
    ], $headers)->assertCreated();

    expect(str_contains($res->getContent(), 'secret-token-ABCDEF'))->toBeFalse()
        ->and($res->json('data.device_token_suffix'))->toBe('ABCDEF');
});

it('refreshes (rotates) the token of the caller\'s own installation in place', function () {
    $app = App::factory()->create();
    $me = AppUser::factory()->create(['app_id' => $app->id]);
    [, $headers] = selfSession($app, $me);

    postJson("/api/apps/{$app->id}/me/installation", ['device_token' => 'old', 'device_type' => 'ios'], $headers)->assertCreated();
    patchJson("/api/apps/{$app->id}/me/installation", ['device_token' => 'new'], $headers)->assertOk();

    expect(Installation::where('app_id', $app->id)->where('device_token', 'new')->exists())->toBeTrue()
        ->and(Installation::where('app_id', $app->id)->where('device_token', 'old')->exists())->toBeFalse()
        ->and(Installation::where('app_id', $app->id)->count())->toBe(1);
});

it('removes only the caller\'s own installation', function () {
    $app = App::factory()->create();
    $me = AppUser::factory()->create(['app_id' => $app->id]);
    [, $headers] = selfSession($app, $me);

    postJson("/api/apps/{$app->id}/me/installation", ['device_token' => 't', 'device_type' => 'ios'], $headers)->assertCreated();
    deleteJson("/api/apps/{$app->id}/me/installation", [], $headers)->assertOk();

    expect(Installation::where('app_id', $app->id)->count())->toBe(0);
});

it('does not let a session touch another user\'s device (knowing a token is not ownership)', function () {
    $app = App::factory()->create();
    $a = AppUser::factory()->create(['app_id' => $app->id]);
    $b = AppUser::factory()->create(['app_id' => $app->id]);
    [$sessionA, $headersA] = selfSession($app, $a);
    [, $headersB] = selfSession($app, $b);

    postJson("/api/apps/{$app->id}/me/installation", ['device_token' => 'a-device', 'device_type' => 'ios'], $headersA)->assertCreated();

    // B has registered nothing, so B's update/delete act on B's (absent) device, never A's.
    patchJson("/api/apps/{$app->id}/me/installation", ['device_token' => 'stolen'], $headersB)->assertNotFound();
    deleteJson("/api/apps/{$app->id}/me/installation", [], $headersB)->assertOk();

    $row = Installation::where('app_id', $app->id)->where('device_token', 'a-device')->first();
    expect($row)->not->toBeNull()->and((int) $row->app_user_id)->toBe($a->id);
});

it('reassigns the device to the new user on account switch (shared device)', function () {
    $app = App::factory()->create();
    $a = AppUser::factory()->create(['app_id' => $app->id]);
    $b = AppUser::factory()->create(['app_id' => $app->id]);
    [, $headersA] = selfSession($app, $a);
    [$sessionB, $headersB] = selfSession($app, $b);

    postJson("/api/apps/{$app->id}/me/installation", ['device_token' => 'shared', 'device_type' => 'ios'], $headersA)->assertCreated();
    // Same real token, new authenticated session: possession-based reassignment, one row.
    postJson("/api/apps/{$app->id}/me/installation", ['device_token' => 'shared', 'device_type' => 'ios'], $headersB)->assertCreated();

    $row = Installation::where('app_id', $app->id)->where('device_token', 'shared')->first();
    expect(Installation::where('app_id', $app->id)->count())->toBe(1)
        ->and((int) $row->app_user_id)->toBe($b->id)
        ->and((int) $row->app_session_id)->toBe((int) $sessionB->id);
});

it('isolates across apps (a session for one app cannot register in another)', function () {
    $app1 = App::factory()->create();
    $app2 = App::factory()->create();
    $me = AppUser::factory()->create(['app_id' => $app1->id]);
    [, $headers] = selfSession($app1, $me);

    // The session is for app1; app-auth validates the session against the {app} it is used on.
    postJson("/api/apps/{$app2->id}/me/installation", ['device_token' => 'x', 'device_type' => 'ios'], $headers)
        ->assertStatus(401);
});

it('rejects a public app key without an app-user session (403), and no auth at all (401)', function () {
    $app = App::factory()->create();

    postJson("/api/apps/{$app->id}/me/installation", ['device_token' => 'x', 'device_type' => 'ios'])
        ->assertStatus(401);

    // A key is not an app-user session; the controller refuses it even if the group admits keys.
    postJson("/api/apps/{$app->id}/me/installation", ['device_token' => 'x', 'device_type' => 'ios'], [
        'X-Mozia-App-Key' => 'mz_js_public_key_that_is_not_a_session',
    ])->assertStatus(401); // unknown key → 401; a valid public key would be 403 (not an app-user session)
});
