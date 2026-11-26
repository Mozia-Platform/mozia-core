<?php

use App\Enums\AppKeyType;
use App\Enums\Permission;
use App\Models\User;
use App\Realtime\RealtimeCredentialReference;
use App\Realtime\RealtimeSubscriptionManager;
use Illuminate\Testing\TestResponse;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppRole;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;

/*
|--------------------------------------------------------------------------
| Sign out everywhere: POST /api/apps/{app}/app-users/{appUser}/sessions/revoke
|--------------------------------------------------------------------------
|
| Revokes every session one app user holds on one app, with the same gate as
| revoking a single session (`sessions.revoke`, AppPolicy::manageSessions). It
| answers the number of sessions revoked. The user is not disabled.
|
| App users are per app (`app_users.app_id`, unique on app_id + email): the same
| person signed up to two apps is two AppUser rows, so "everywhere" means every
| device on this app, never another app.
*/

/** A session for the app user; returns the raw token, as login would. */
function soeSession(App $app, AppUser $appUser): string
{
    $raw = 'mz_session_'.bin2hex(random_bytes(16));
    AppSession::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
        'token_hash' => AppSession::hashToken($raw),
        'expires_at' => now()->addDay(),
    ]);

    return $raw;
}

function soeMe(App $app, string $token): TestResponse
{
    return test()->withHeaders(['X-Mozia-Session-Token' => $token])
        ->getJson("/api/apps/{$app->id}/auth/me");
}

function soeUrl(App $app, AppUser $appUser): string
{
    return "/api/apps/{$app->id}/app-users/{$appUser->id}/sessions/revoke";
}

/**
 * @param  array<Permission>  $permissions
 */
function soeMember(App $app, string $slug, array $permissions): User
{
    $member = User::factory()->create();

    AppRole::query()->updateOrCreate(['app_id' => $app->id, 'slug' => $slug], [
        'name' => ucfirst($slug),
        'is_system' => false,
        'permissions' => array_fill_keys(array_map(fn (Permission $p): string => $p->value, $permissions), true),
    ]);
    $app->users()->attach($member->id, ['role' => $slug]);

    return $member;
}

/** The `data-page` payload Inertia serializes into the document. */
function soeProps(TestResponse $response): array
{
    preg_match('/data-page="([^"]*)"/', (string) $response->getContent(), $m);

    return json_decode(html_entity_decode($m[1] ?? '{}', ENT_QUOTES), true)['props'] ?? [];
}

/**
 * Owner and app; the target with two sessions; another user of the same app with one;
 * and a second app holding an app user with the target's email and its own session.
 */
function soeFixture(): array
{
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);

    $target = AppUser::factory()->create(['app_id' => $app->id, 'email' => 'ann@soe.test', 'password' => 'password']);
    $other = AppUser::factory()->create(['app_id' => $app->id, 'email' => 'bob@soe.test']);

    $otherApp = App::factory()->create(['owner_id' => $owner->id]);
    $targetElsewhere = AppUser::factory()->create(['app_id' => $otherApp->id, 'email' => 'ann@soe.test']);

    return [
        'owner' => $owner,
        'app' => $app,
        'target' => $target,
        'targetTokens' => [soeSession($app, $target), soeSession($app, $target)],
        'other' => $other,
        'otherToken' => soeSession($app, $other),
        'otherApp' => $otherApp,
        'targetElsewhere' => $targetElsewhere,
        'elsewhereToken' => soeSession($otherApp, $targetElsewhere),
    ];
}

function soeAssertNothingRevoked(array $f): void
{
    expect(AppSession::query()->where('app_user_id', $f['target']->id)->count())->toBe(2);
    soeMe($f['app'], $f['targetTokens'][0])->assertOk();
}

// ── Authorized ──────────────────────────────────────────────

test('the owner signs an app user out of every session on the app', function () {
    $f = soeFixture();

    foreach ($f['targetTokens'] as $token) {
        soeMe($f['app'], $token)->assertOk();
    }

    $this->actingAs($f['owner'], 'sanctum')
        ->postJson(soeUrl($f['app'], $f['target']))
        ->assertOk()
        ->assertExactJson([
            'success' => true,
            'data' => ['app_user_id' => $f['target']->id, 'revoked_sessions' => 2],
        ]);

    expect(AppSession::query()->where('app_user_id', $f['target']->id)->count())->toBe(0);

    foreach ($f['targetTokens'] as $token) {
        soeMe($f['app'], $token)->assertUnauthorized();
        $this->withHeaders(['X-Mozia-Session-Token' => $token])
            ->getJson("/api/apps/{$f['app']->id}/collections")
            ->assertUnauthorized();
    }
});

test('other users of the app and the same person in another app keep their sessions', function () {
    $f = soeFixture();

    $this->actingAs($f['owner'], 'sanctum')->postJson(soeUrl($f['app'], $f['target']))->assertOk();

    soeMe($f['app'], $f['otherToken'])->assertOk()->assertJsonPath('data.user.email', 'bob@soe.test');
    soeMe($f['otherApp'], $f['elsewhereToken'])->assertOk()->assertJsonPath('data.user.email', 'ann@soe.test');

    expect(AppSession::query()->where('app_user_id', $f['other']->id)->count())->toBe(1)
        ->and(AppSession::query()->where('app_user_id', $f['targetElsewhere']->id)->count())->toBe(1);
});

test('a member whose role grants sessions.revoke can sign a user out everywhere', function () {
    $f = soeFixture();
    $operator = soeMember($f['app'], 'support', [Permission::SessionsRevoke]);

    $this->actingAs($operator, 'sanctum')
        ->postJson(soeUrl($f['app'], $f['target']))
        ->assertOk()
        ->assertJsonPath('data.revoked_sessions', 2);
});

test('signing out drops the realtime subscriptions of every revoked session', function () {
    $f = soeFixture();
    $sessionIds = AppSession::query()->where('app_user_id', $f['target']->id)->pluck('id')->all();

    $this->mock(RealtimeSubscriptionManager::class, function ($mock) use ($sessionIds): void {
        foreach ($sessionIds as $sessionId) {
            $mock->shouldReceive('removeByCredential')->once()->withArgs(
                fn (RealtimeCredentialReference $ref): bool => $ref->type === RealtimeCredentialReference::APP_SESSION
                    && $ref->id === $sessionId
            );
        }
    });

    $this->actingAs($f['owner'], 'sanctum')->postJson(soeUrl($f['app'], $f['target']))->assertOk();
});

test('a user with no sessions answers 200 with a count of 0', function () {
    $f = soeFixture();
    $idle = AppUser::factory()->create(['app_id' => $f['app']->id]);

    $this->actingAs($f['owner'], 'sanctum')
        ->postJson(soeUrl($f['app'], $idle))
        ->assertOk()
        ->assertJsonPath('data.revoked_sessions', 0);

    soeAssertNothingRevoked($f);
});

test('the user can sign in again afterwards', function () {
    $f = soeFixture();

    $this->actingAs($f['owner'], 'sanctum')->postJson(soeUrl($f['app'], $f['target']))->assertOk();
    $this->app['auth']->forgetGuards();

    $login = $this->postJson("/api/apps/{$f['app']->id}/auth/login", [
        'email' => 'ann@soe.test',
        'password' => 'password',
    ])->assertOk();

    $token = $login->json('data.session_token');
    expect($token)->toBeString();
    soeMe($f['app'], $token)->assertOk()->assertJsonPath('data.user.email', 'ann@soe.test');
});

test('a master key can sign a user out everywhere; a REST key cannot', function () {
    $f = soeFixture();
    $rest = AppKey::factory()->ofType(AppKeyType::RestApiKey)->create(['app_id' => $f['app']->id]);
    $master = AppKey::factory()->ofType(AppKeyType::MasterKey)->create(['app_id' => $f['app']->id]);

    $this->withHeaders(['X-Mozia-Api-Key' => $rest->rawKey])
        ->postJson(soeUrl($f['app'], $f['target']))
        ->assertForbidden();
    soeAssertNothingRevoked($f);

    $this->withHeaders(['X-Mozia-Api-Key' => $master->rawKey])
        ->postJson(soeUrl($f['app'], $f['target']))
        ->assertOk()
        ->assertJsonPath('data.revoked_sessions', 2);
});

// ── Refused ─────────────────────────────────────────────────

test('a viewer is refused', function () {
    $f = soeFixture();
    $viewer = User::factory()->create();
    $f['app']->users()->attach($viewer->id, ['role' => 'viewer']);

    $this->actingAs($viewer, 'sanctum')->postJson(soeUrl($f['app'], $f['target']))->assertForbidden();

    soeAssertNothingRevoked($f);
});

test('a member who may only read sessions and app users is refused', function () {
    $f = soeFixture();
    $reader = soeMember($f['app'], 'reader', [Permission::SessionsRead, Permission::AppUsersRead]);

    $this->actingAs($reader, 'sanctum')->postJson(soeUrl($f['app'], $f['target']))->assertForbidden();

    soeAssertNothingRevoked($f);
});

test('a member of another app is refused', function () {
    $f = soeFixture();
    $outsider = User::factory()->create();
    $theirApp = App::factory()->create(['owner_id' => $outsider->id]);
    $theirApp->users()->attach($outsider->id, ['role' => 'admin']);

    $this->actingAs($outsider, 'sanctum')->postJson(soeUrl($f['app'], $f['target']))->assertForbidden();

    soeAssertNothingRevoked($f);
});

test('an unauthenticated request is refused', function () {
    $f = soeFixture();

    $this->postJson(soeUrl($f['app'], $f['target']))->assertUnauthorized();
    // An app user's own session is not a management credential.
    $this->withHeaders(['X-Mozia-Session-Token' => $f['targetTokens'][0]])
        ->postJson(soeUrl($f['app'], $f['target']))
        ->assertUnauthorized();

    soeAssertNothingRevoked($f);
});

test('an app user of another app answers 404 and keeps their sessions', function () {
    $f = soeFixture();

    // The owner manages both apps, but the user belongs to the other one.
    $this->actingAs($f['owner'], 'sanctum')
        ->postJson(soeUrl($f['app'], $f['targetElsewhere']))
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');

    soeMe($f['otherApp'], $f['elsewhereToken'])->assertOk();
    expect(AppSession::query()->where('app_user_id', $f['targetElsewhere']->id)->count())->toBe(1);
});

test('an app user id that does not exist answers 404', function () {
    $f = soeFixture();

    $this->actingAs($f['owner'], 'sanctum')
        ->postJson("/api/apps/{$f['app']->id}/app-users/999999999/sessions/revoke")
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');
});

// ── App users page ──────────────────────────────────────────

test('the app users page offers sign-out only with sessions.revoke', function () {
    $f = soeFixture();
    $reader = soeMember($f['app'], 'reader', [Permission::AppUsersRead]);
    $support = soeMember($f['app'], 'support', [Permission::AppUsersRead, Permission::SessionsRevoke]);

    $owner = soeProps($this->actingAs($f['owner'])->get("/apps/{$f['app']->id}/users")->assertOk());
    $readerProps = soeProps($this->actingAs($reader)->get("/apps/{$f['app']->id}/users")->assertOk());
    $supportProps = soeProps($this->actingAs($support)->get("/apps/{$f['app']->id}/users")->assertOk());

    expect($owner['can']['revokeSessions'])->toBeTrue()
        ->and($readerProps['can']['revokeSessions'])->toBeFalse()
        ->and($supportProps['can']['revokeSessions'])->toBeTrue();
});
