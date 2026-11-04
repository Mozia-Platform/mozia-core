<?php

use App\Enums\Permission;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppRole;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Apps\app\Models\Installation;

/**
 * AUTH-04 — an app's end users are not staff directory.
 *
 * `/apps/{app}/users` and `/apps/{app}/push` authorized `view` on the App, which is bare
 * membership, and then served the whole app-user roster with email addresses. Records
 * have had per-principal authorization since DATA-02; the people behind them had none.
 *
 * Assertions read the serialized Inertia payload, not the rendered UI: a component that
 * declines to paint an address is not an access control.
 */

/** The actual `data-page` payload Inertia serializes into the document. */
function auth04Props(TestResponse $response): array
{
    preg_match('/data-page="([^"]*)"/', (string) $response->getContent(), $m);

    return json_decode(html_entity_decode($m[1] ?? '{}', ENT_QUOTES), true)['props'] ?? [];
}

/**
 * @param  array<Permission>  $permissions
 */
function auth04Member(App $app, string $slug, array $permissions): User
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

function auth04Fixture(): array
{
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);

    $appUser = AppUser::factory()->create([
        'app_id' => $app->id,
        'name' => 'Ann Roster',
        'email' => 'ann@auth04.test',
    ]);

    Installation::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
    ]);

    return [$app, $appUser, $owner];
}

/*
|--------------------------------------------------------------------------
| The roster pages
|--------------------------------------------------------------------------
*/

it('refuses the app user roster to a member with no explicit grant', function (): void {
    [$app] = auth04Fixture();
    $member = auth04Member($app, 'records-only', [Permission::RecordsRead, Permission::CollectionsRead]);

    $this->actingAs($member)->get("/apps/{$app->id}/users")->assertForbidden();
});

it('leaks no app user address to a member with no explicit grant', function (): void {
    [$app] = auth04Fixture();
    $member = auth04Member($app, 'records-only', [Permission::RecordsRead]);

    $response = $this->actingAs($member)->get("/apps/{$app->id}/users");

    expect(auth04Props($response)['appUsers'] ?? null)->toBeNull()
        ->and((string) $response->getContent())->not->toContain('ann@auth04.test')
        ->and((string) $response->getContent())->not->toContain('Ann Roster');
});

it('refuses the push page to a member with no explicit grant', function (): void {
    [$app] = auth04Fixture();
    $member = auth04Member($app, 'records-only', [Permission::RecordsRead]);

    $response = $this->actingAs($member)->get("/apps/{$app->id}/push");

    $response->assertForbidden();
    expect((string) $response->getContent())->not->toContain('ann@auth04.test');
});

it('serves the roster to a member holding app_users.read', function (): void {
    [$app, $appUser] = auth04Fixture();
    $operator = auth04Member($app, 'support', [Permission::AppUsersRead]);

    $response = $this->actingAs($operator)->get("/apps/{$app->id}/users")->assertOk();
    $rows = data_get(auth04Props($response), 'appUsers.data');

    expect(collect($rows)->pluck('id'))->toContain($appUser->id)
        ->and(collect($rows)->pluck('email'))->toContain('ann@auth04.test');
});

it('serves the roster to the app owner', function (): void {
    [$app, , $owner] = auth04Fixture();

    $this->actingAs($owner)->get("/apps/{$app->id}/users")->assertOk();
});

it('serves the roster to a super admin who is not a member', function (): void {
    [$app] = auth04Fixture();
    $admin = User::factory()->create(['is_super_admin' => true]);

    $this->actingAs($admin)->get("/apps/{$app->id}/users")->assertOk();
});

it('refuses the roster to a member of another app', function (): void {
    [$app] = auth04Fixture();
    [$other] = auth04Fixture();
    $outsider = auth04Member($other, 'support', [Permission::AppUsersRead]);

    $this->actingAs($outsider)->get("/apps/{$app->id}/users")->assertForbidden();
});

/*
|--------------------------------------------------------------------------
| Least privilege inside the payloads
|--------------------------------------------------------------------------
*/

it('omits app user addresses from the push page without app_users.read', function (): void {
    [$app] = auth04Fixture();
    $operator = auth04Member($app, 'installations', [Permission::InstallationsRead]);

    $response = $this->actingAs($operator)->get("/apps/{$app->id}/push")->assertOk();

    expect((string) $response->getContent())->not->toContain('ann@auth04.test');
});

it('includes app user addresses on the push page with app_users.read', function (): void {
    [$app] = auth04Fixture();
    $operator = auth04Member($app, 'support-push', [Permission::InstallationsRead, Permission::AppUsersRead]);

    $response = $this->actingAs($operator)->get("/apps/{$app->id}/push")->assertOk();

    expect((string) $response->getContent())->toContain('ann@auth04.test');
});

it('omits the address from the installations API without app_users.read', function (): void {
    [$app] = auth04Fixture();
    $operator = auth04Member($app, 'installations', [Permission::InstallationsRead]);

    $body = $this->actingAs($operator, 'sanctum')
        ->getJson("/api/apps/{$app->id}/installations")
        ->assertOk()->json();

    expect(json_encode($body))->not->toContain('ann@auth04.test');
});

it('omits the address from the sessions API without app_users.read', function (): void {
    [$app, $appUser] = auth04Fixture();
    AppSession::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
        'token_hash' => AppSession::hashToken('mz_session_auth04'),
        'expires_at' => now()->addDay(),
    ]);
    $operator = auth04Member($app, 'sessions', [Permission::SessionsRead]);

    $body = $this->actingAs($operator, 'sanctum')
        ->getJson("/api/apps/{$app->id}/sessions")
        ->assertOk()->json();

    expect(json_encode($body))->not->toContain('ann@auth04.test');
});

it('names app users in a relation picker only for an authorized operator', function (): void {
    [$app, $appUser] = auth04Fixture();

    $people = \Modules\Collections\app\Models\Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'assignments',
        'app_user_permissions' => ['read' => true],
        'schema' => ['fields' => [
            ['name' => 'title', 'type' => 'string'],
            ['name' => 'assignee', 'type' => 'relation', 'target_collection' => 'app_users', 'mode' => 'one'],
        ]],
    ]);

    $reader = auth04Member($app, 'records-only', [Permission::RecordsRead]);
    $support = auth04Member($app, 'support', [Permission::RecordsRead, Permission::AppUsersRead]);

    $withoutGrant = $this->actingAs($reader)->get("/apps/{$app->id}/collections/{$people->id}/records")->assertOk();
    expect((string) $withoutGrant->getContent())->not->toContain('Ann Roster');
    expect(data_get(auth04Props($withoutGrant), 'relationFieldOptions.assignee.options.0.label'))
        ->toBe("App user #{$appUser->id}");

    $withGrant = $this->actingAs($support)->get("/apps/{$app->id}/collections/{$people->id}/records")->assertOk();
    expect(data_get(auth04Props($withGrant), 'relationFieldOptions.assignee.options.0.label'))
        ->toContain('Ann Roster');

    // Either way the id is the thing the picker submits, so the control still works.
    expect(data_get(auth04Props($withoutGrant), 'relationFieldOptions.assignee.options.0.id'))
        ->toBe($appUser->id);
});

it('does not hand the address to a dashboard member through a relation include', function (): void {
    [$app, $appUser] = auth04Fixture();

    $people = \Modules\Collections\app\Models\Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'assignments',
        'app_user_permissions' => ['read' => true],
        'schema' => ['fields' => [
            ['name' => 'title', 'type' => 'string'],
            ['name' => 'assignee', 'type' => 'relation', 'target_collection' => 'app_users', 'mode' => 'one'],
        ]],
    ]);
    \Modules\Records\app\Models\Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $people->id,
        'data' => ['title' => 'task', 'assignee' => $appUser->id],
    ]);

    $reader = auth04Member($app, 'records-only', [Permission::RecordsRead]);
    $support = auth04Member($app, 'support', [Permission::RecordsRead, Permission::AppUsersRead]);

    // `?include=` resolves the relation to the app user. Before AUTH-04 this was the way
    // around the roster page: the resolver treated any dashboard viewer as administrative.
    $withoutGrant = $this->actingAs($reader, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$people->id}/records?include=assignee")
        ->assertOk()->json();

    expect(json_encode($withoutGrant))->toContain('Ann Roster')
        ->and(json_encode($withoutGrant))->not->toContain('ann@auth04.test');

    $withGrant = $this->actingAs($support, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$people->id}/records?include=assignee")
        ->assertOk()->json();

    expect(json_encode($withGrant))->toContain('ann@auth04.test');
});

/*
|--------------------------------------------------------------------------
| The way around the gates, found in review
|--------------------------------------------------------------------------
*/

it('serves no sessions or installations on the settings page without their capabilities', function (): void {
    [$app, $appUser] = auth04Fixture();
    AppSession::factory()->create([
        'app_id' => $app->id, 'app_user_id' => $appUser->id,
        'token_hash' => AppSession::hashToken('mz_session_settings'), 'expires_at' => now()->addDay(),
    ]);
    $nobody = auth04Member($app, 'nobody', []);

    // This page authorized `view` and then served keys, sessions and installations --
    // the same rows the API serves under three different capabilities, and the same
    // app-user names the push page was just gated to protect.
    $response = $this->actingAs($nobody)->get("/apps/{$app->id}/settings")->assertOk();
    $props = auth04Props($response);

    expect($props['sessions']['data'] ?? $props['sessions'])->toBeEmpty()
        ->and($props['installations']['data'] ?? $props['installations'])->toBeEmpty()
        ->and($props['keys']['data'] ?? $props['keys'])->toBeEmpty()
        ->and((string) $response->getContent())->not->toContain('Ann Roster');
});

it('still serves those blocks to a member holding their capabilities', function (): void {
    [$app, $appUser] = auth04Fixture();
    AppSession::factory()->create([
        'app_id' => $app->id, 'app_user_id' => $appUser->id,
        'token_hash' => AppSession::hashToken('mz_session_settings2'), 'expires_at' => now()->addDay(),
    ]);
    $operator = auth04Member($app, 'ops', [Permission::SessionsRead, Permission::InstallationsRead]);

    $props = auth04Props($this->actingAs($operator)->get("/apps/{$app->id}/settings")->assertOk());

    expect($props['sessions']['data'] ?? $props['sessions'])->not->toBeEmpty()
        ->and($props['installations']['data'] ?? $props['installations'])->not->toBeEmpty();
});

it('keeps the address in the installations API for a server-side key', function (): void {
    [$app] = auth04Fixture();
    $key = \Modules\Apps\app\Models\AppKey::factory()
        ->ofType(\App\Enums\AppKeyType::MasterKey)
        ->create(['app_id' => $app->id]);

    // A key never gets Auth::setUser(), so a check that only read $request->user()
    // would have quietly dropped this field from the SDK contract for every secret key.
    // The rule has to match RecordRelationResolver: secret keys are administrative.
    $body = $this->withHeaders(['X-Mozia-Api-Key' => $key->key_value])
        ->getJson("/api/apps/{$app->id}/installations")
        ->assertOk()->json();

    expect(json_encode($body))->toContain('ann@auth04.test');
});

it('withholds the address from a public client key', function (): void {
    [$app] = auth04Fixture();
    $key = \Modules\Apps\app\Models\AppKey::factory()
        ->ofType(\App\Enums\AppKeyType::ClientKey)
        ->create(['app_id' => $app->id]);

    $response = $this->withHeaders(['X-Mozia-Api-Key' => $key->key_value])
        ->getJson("/api/apps/{$app->id}/installations");

    // A public key holds no installations.read capability at all, so it never reaches
    // the payload -- but if that ever changes, the address must still not be in it.
    expect($response->status())->toBeIn([401, 403, 404]);
    expect($response->getContent())->not->toContain('ann@auth04.test');
});

it('redacts an email address out of a logged response body', function (): void {
    $redactor = app(\App\Support\Security\SensitiveDataRedactor::class);

    $redacted = $redactor->redact([
        'data' => [['app_user' => ['name' => 'Ann Roster', 'email' => 'ann@auth04.test']]],
    ]);

    // Devtools re-serves logged bodies under `devtools.read` alone, which is not
    // `app_users.read`.
    expect(json_encode($redacted))->not->toContain('ann@auth04.test')
        ->and(json_encode($redacted))->toContain('Ann Roster');
});

/*
|--------------------------------------------------------------------------
| The permission itself
|--------------------------------------------------------------------------
*/

it('grants app_users.read to nobody by default', function (): void {
    expect(Permission::viewerDefaults())->not->toHaveKey(Permission::AppUsersRead->value)
        ->and(Permission::editorDefaults())->not->toHaveKey(Permission::AppUsersRead->value);

    // Admin holds everything, which is what `all()` means.
    expect(Permission::adminDefaults())->toHaveKey(Permission::AppUsersRead->value);
});
