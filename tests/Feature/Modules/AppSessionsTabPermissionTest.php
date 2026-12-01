<?php

use App\Enums\Permission;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppRole;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Apps\app\Models\Installation;

/*
|--------------------------------------------------------------------------
| Sessions & Installations tab: what the page offers is what the API allows
|--------------------------------------------------------------------------
|
| The settings page sent sessions only with `sessions.read` and installations only
| with `installations.read`, but nothing told the tab why a list was empty, so a
| member without the capability read "No active sessions", and every listed row
| carried a Revoke / Remove button whose API call answered 403 (and the page then
| reloaded as if it had worked). The payload now carries one `can` flag per policy
| ability the matching API route authorizes; the API gates are unchanged.
*/

/** The `data-page` payload Inertia serializes into the document. */
function sesstabProps(TestResponse $response): array
{
    preg_match('/data-page="([^"]*)"/', (string) $response->getContent(), $m);

    return json_decode(html_entity_decode($m[1] ?? '{}', ENT_QUOTES), true)['props'] ?? [];
}

/**
 * @param  array<Permission>  $permissions
 */
function sesstabMember(App $app, string $slug, array $permissions): User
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

/**
 * An app with an owner, one live session and one installation, both belonging to an
 * app user whose name must not reach a member without the matching read capability.
 *
 * @return array{0: App, 1: User, 2: AppSession, 3: Installation}
 */
function sesstabFixture(): array
{
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);

    $appUser = AppUser::factory()->create([
        'app_id' => $app->id,
        'name' => 'Sasha Sessiontab',
        'email' => 'sasha@sesstab.test',
    ]);

    $session = AppSession::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
        'token_hash' => AppSession::hashToken('mz_session_sesstab_'.$app->id),
        'expires_at' => now()->addDay(),
    ]);

    $installation = Installation::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
    ]);

    return [$app, $owner, $session, $installation];
}

/**
 * @return array<string, bool>
 */
function sesstabCan(TestResponse $response): array
{
    return sesstabProps($response)['can'] ?? [];
}

function sesstabAssertUntouched(AppSession $session, Installation $installation): void
{
    expect(AppSession::query()->whereKey($session->id)->exists())->toBeTrue()
        ->and(Installation::query()->whereKey($installation->id)->exists())->toBeTrue();
}

// ── Settings page props per role ────────────────────────────

test('the owner gets both lists and every capability flag', function () {
    [$app, $owner] = sesstabFixture();

    $props = sesstabProps($this->actingAs($owner)->get("/apps/{$app->id}/settings")->assertOk());

    expect($props['can'])->toBe([
        'manageKeys' => true,
        'manageMasterKeys' => true,
        'viewSessions' => true,
        'revokeSessions' => true,
        'viewInstallations' => true,
        'deleteInstallations' => true,
    ])
        ->and($props['sessions']['data'])->toHaveCount(1)
        ->and($props['installations']['data'])->toHaveCount(1);
});

test('each session row names its app user under app_user, which the page labels it by', function () {
    [$app, $owner, $session] = sesstabFixture();

    $props = sesstabProps($this->actingAs($owner)->get("/apps/{$app->id}/settings")->assertOk());
    $row = $props['sessions']['data'][0];

    // resources/js/types/mozia.ts AppSession reads app_user_id and app_user.name; the old
    // user_id / user keys were never sent, so every row read "User #undefined".
    expect($row['app_user_id'])->toBe($session->app_user_id)
        ->and($row['app_user']['name'])->toBe('Sasha Sessiontab')
        ->and($row)->not->toHaveKeys(['user', 'user_id', 'token', 'token_hash']);
});

test('each installation row names its app user under app_user, with the email only for the owner', function () {
    [$app, $owner, , $installation] = sesstabFixture();
    $deviceReader = sesstabMember($app, 'device-reader', [Permission::InstallationsRead]);

    $ownerRow = sesstabProps($this->actingAs($owner)->get("/apps/{$app->id}/settings")->assertOk())['installations']['data'][0];
    $readerRow = sesstabProps($this->actingAs($deviceReader)->get("/apps/{$app->id}/settings")->assertOk())['installations']['data'][0];

    // resources/js/types/mozia.ts Installation reads app_user_id and app_user.name; the old
    // user_id / user keys were never sent, so device rows never showed whose device it was.
    expect($ownerRow['app_user_id'])->toBe($installation->app_user_id)
        ->and($ownerRow['app_user']['name'])->toBe('Sasha Sessiontab')
        ->and($ownerRow['app_user']['email'])->toBe('sasha@sesstab.test')
        ->and($ownerRow)->not->toHaveKeys(['user', 'user_id'])
        // installations.read alone names the account but never reveals its address (AUTH-04).
        ->and($readerRow['app_user']['name'])->toBe('Sasha Sessiontab')
        ->and($readerRow['app_user'])->not->toHaveKey('email');
});

test('an installation whose app user was deleted keeps its row without any identity', function () {
    [$app, $owner, , $installation] = sesstabFixture();
    AppUser::query()->whereKey($installation->app_user_id)->delete();

    $response = $this->actingAs($owner)->get("/apps/{$app->id}/settings")->assertOk();
    $row = sesstabProps($response)['installations']['data'][0];

    expect($row['id'])->toBe($installation->id)
        ->and($row['app_user_id'])->toBeNull()
        ->and($row['app_user'])->toBeNull()
        ->and((string) $response->getContent())->not->toContain('sasha@sesstab.test');
});

test('the push page installations carry app_user, the key its device table reads', function () {
    [$app, $owner] = sesstabFixture();

    $row = sesstabProps($this->actingAs($owner)->get("/apps/{$app->id}/push")->assertOk())['installations']['data'][0];

    // resources/js/push/InstallationTable.tsx shows app_user.name in its User column.
    expect($row['app_user']['name'])->toBe('Sasha Sessiontab')
        ->and($row)->not->toHaveKey('user');
});

test('a member with only sessions.read sees sessions but no revoke and no installations', function () {
    [$app] = sesstabFixture();
    $reader = sesstabMember($app, 'session-reader', [Permission::SessionsRead]);

    $response = $this->actingAs($reader)->get("/apps/{$app->id}/settings")->assertOk();
    $props = sesstabProps($response);

    expect($props['can'])->toBe([
        'manageKeys' => false,
        'manageMasterKeys' => false,
        'viewSessions' => true,
        'revokeSessions' => false,
        'viewInstallations' => false,
        'deleteInstallations' => false,
    ])
        ->and($props['sessions']['data'])->toHaveCount(1)
        ->and($props['installations']['data'])->toBeEmpty();
});

test('a member with neither capability gets no rows and flags that say so', function () {
    [$app] = sesstabFixture();
    $member = sesstabMember($app, 'records-only', [Permission::RecordsRead, Permission::CollectionsRead]);

    $response = $this->actingAs($member)->get("/apps/{$app->id}/settings")->assertOk();
    $props = sesstabProps($response);

    expect($props['can'])->toBe([
        'manageKeys' => false,
        'manageMasterKeys' => false,
        'viewSessions' => false,
        'revokeSessions' => false,
        'viewInstallations' => false,
        'deleteInstallations' => false,
    ])
        ->and($props['sessions']['data'])->toBeEmpty()
        ->and($props['installations']['data'])->toBeEmpty()
        ->and((string) $response->getContent())->not->toContain('Sasha Sessiontab');
});

test('a member holding the four session and installation capabilities gets every flag', function () {
    [$app] = sesstabFixture();
    $operator = sesstabMember($app, 'operator', [
        Permission::SessionsRead,
        Permission::SessionsRevoke,
        Permission::InstallationsRead,
        Permission::InstallationsDelete,
    ]);

    $can = sesstabCan($this->actingAs($operator)->get("/apps/{$app->id}/settings")->assertOk());

    expect($can['viewSessions'])->toBeTrue()
        ->and($can['revokeSessions'])->toBeTrue()
        ->and($can['viewInstallations'])->toBeTrue()
        ->and($can['deleteInstallations'])->toBeTrue()
        ->and($can['manageKeys'])->toBeFalse();
});

test('a write capability without its read capability is reported as it is', function () {
    [$app] = sesstabFixture();
    // The tab then shows the no-access notice for the list: the flag is not upgraded,
    // and the page sends no rows.
    $member = sesstabMember($app, 'revoke-only', [Permission::SessionsRevoke, Permission::InstallationsDelete]);

    $props = sesstabProps($this->actingAs($member)->get("/apps/{$app->id}/settings")->assertOk());

    expect($props['can']['viewSessions'])->toBeFalse()
        ->and($props['can']['revokeSessions'])->toBeTrue()
        ->and($props['can']['viewInstallations'])->toBeFalse()
        ->and($props['can']['deleteInstallations'])->toBeTrue()
        ->and($props['sessions']['data'])->toBeEmpty()
        ->and($props['installations']['data'])->toBeEmpty();
});

test('a member of another app is refused the settings page', function () {
    [$app] = sesstabFixture();
    [, $otherOwner] = sesstabFixture();

    $this->actingAs($otherOwner)->get("/apps/{$app->id}/settings")->assertForbidden();
});

test('a guest is sent to the login page', function () {
    [$app] = sesstabFixture();

    $this->get("/apps/{$app->id}/settings")->assertRedirect('/login');
});

// ── API enforcement for the tab's actions ───────────────────

test('a member with only sessions.read is refused revoke and delete by the API', function () {
    [$app, , $session, $installation] = sesstabFixture();
    $reader = sesstabMember($app, 'session-reader', [Permission::SessionsRead]);

    $this->actingAs($reader, 'sanctum')
        ->postJson("/api/apps/{$app->id}/sessions/{$session->id}/revoke")
        ->assertForbidden();
    $this->actingAs($reader, 'sanctum')
        ->deleteJson("/api/apps/{$app->id}/installations/{$installation->id}")
        ->assertForbidden();

    sesstabAssertUntouched($session, $installation);
});

test('a member with neither capability is refused revoke and delete by the API', function () {
    [$app, , $session, $installation] = sesstabFixture();
    $member = sesstabMember($app, 'records-only', [Permission::RecordsRead]);

    $this->actingAs($member, 'sanctum')
        ->postJson("/api/apps/{$app->id}/sessions/{$session->id}/revoke")
        ->assertForbidden();
    $this->actingAs($member, 'sanctum')
        ->deleteJson("/api/apps/{$app->id}/installations/{$installation->id}")
        ->assertForbidden();

    sesstabAssertUntouched($session, $installation);
});

test('a member of another app is refused revoke and delete by the API', function () {
    [$app, , $session, $installation] = sesstabFixture();
    [$otherApp, $otherOwner] = sesstabFixture();

    $this->actingAs($otherOwner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/sessions/{$session->id}/revoke")
        ->assertForbidden();
    $this->actingAs($otherOwner, 'sanctum')
        ->deleteJson("/api/apps/{$app->id}/installations/{$installation->id}")
        ->assertForbidden();

    // Through their own app's URL the rows are not theirs either.
    $this->actingAs($otherOwner, 'sanctum')
        ->postJson("/api/apps/{$otherApp->id}/sessions/{$session->id}/revoke")
        ->assertNotFound();
    $this->actingAs($otherOwner, 'sanctum')
        ->deleteJson("/api/apps/{$otherApp->id}/installations/{$installation->id}")
        ->assertNotFound();

    sesstabAssertUntouched($session, $installation);
});

test('a guest is refused revoke and delete by the API', function () {
    [$app, , $session, $installation] = sesstabFixture();

    $this->postJson("/api/apps/{$app->id}/sessions/{$session->id}/revoke")->assertUnauthorized();
    $this->deleteJson("/api/apps/{$app->id}/installations/{$installation->id}")->assertUnauthorized();

    sesstabAssertUntouched($session, $installation);
});

test('a member with sessions.revoke and installations.delete can revoke and delete', function () {
    [$app, , $session, $installation] = sesstabFixture();
    $operator = sesstabMember($app, 'operator', [Permission::SessionsRevoke, Permission::InstallationsDelete]);

    $this->actingAs($operator, 'sanctum')
        ->postJson("/api/apps/{$app->id}/sessions/{$session->id}/revoke")
        ->assertOk();
    $this->actingAs($operator, 'sanctum')
        ->deleteJson("/api/apps/{$app->id}/installations/{$installation->id}")
        ->assertOk();

    expect(AppSession::query()->whereKey($session->id)->exists())->toBeFalse()
        ->and(Installation::query()->whereKey($installation->id)->exists())->toBeFalse();
});
