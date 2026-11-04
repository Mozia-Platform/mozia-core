<?php

use App\Enums\Permission;
use App\Models\User;
use App\Support\PrincipalDTO;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppRole;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Files\app\Models\File;
use Modules\Records\app\Models\Record;

/**
 * FIX-02D — `users` and `app_users` are separate tables with separate sequences, so
 * their ids overlap by default. The record ACL compared one `users` array against
 * BOTH id spaces, so a dashboard member read and wrote an app user's records purely
 * because the numbers matched.
 *
 * The rule now: a principal is named by `app_users` or by `dashboard_users`, and the
 * legacy bare `users` key grants NOBODY. Two writers filled `users` with two id spaces
 * — the record API takes an `acl` from a dashboard session and from a server
 * integration naming an app user — so a bare number cannot say which person it meant.
 * Reading it as both is the collision; reading it as either silently re-points the
 * other writer's grants at a stranger. So it fails closed and must be migrated.
 *
 * Record ownership is unaffected: the creator is admitted via `created_by`, not via
 * the ACL, so owner-scoped records never depended on the ambiguous key.
 */

/** A dashboard member and an app user deliberately sharing one numeric id. */
function fix02dCollision(array $permissions = [Permission::CollectionsRead, Permission::RecordsRead]): array
{
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);

    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'notes',
        'app_user_permissions' => ['create' => true, 'read' => true, 'update' => true, 'delete' => true],
    ]);

    $dashboardUser = User::factory()->create();

    AppRole::query()->updateOrCreate(
        ['app_id' => $app->id, 'slug' => 'member'],
        [
            'name' => 'Member',
            'permissions' => array_fill_keys(array_map(fn (Permission $p): string => $p->value, $permissions), true),
            'is_system' => false,
        ],
    );
    $app->users()->attach($dashboardUser->id, ['role' => 'member']);

    // Same numeric id, different table. Nothing prevents this and nothing ever did.
    $appUser = AppUser::factory()->make(['app_id' => $app->id]);
    $attributes = $appUser->getAttributes();
    $attributes['id'] = $dashboardUser->id;
    $attributes['created_at'] = now();
    $attributes['updated_at'] = now();
    DB::table('app_users')->insert($attributes);
    $appUser = AppUser::query()->findOrFail($dashboardUser->id);

    return [$app, $collection, $dashboardUser, $appUser];
}

function fix02dSession(App $app, AppUser $appUser): array
{
    $raw = 'mz_session_'.bin2hex(random_bytes(16));

    AppSession::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
        'token_hash' => AppSession::hashToken($raw),
        'expires_at' => now()->addDay(),
    ]);

    return ['X-Mozia-Session-Token' => $raw];
}

function fix02dPrincipal(App $app, AppUser $appUser): PrincipalDTO
{
    return new PrincipalDTO(type: 'app_user', appId: $app->id, appUserId: $appUser->id);
}

/*
|--------------------------------------------------------------------------
| The collision itself
|--------------------------------------------------------------------------
*/

test('the two id spaces genuinely overlap', function (): void {
    [, , $dashboardUser, $appUser] = fix02dCollision();

    expect($appUser->id)->toBe($dashboardUser->id)
        ->and($appUser->getTable())->toBe('app_users');
});

test('a colliding dashboard member cannot read an app users owner-scoped record', function (): void {
    [$app, $collection, $dashboardUser, $appUser] = fix02dCollision();

    $id = $this->postJson(
        "/api/apps/{$app->id}/collections/{$collection->id}/records",
        ['data' => ['title' => 'PRIVATE-TO-APP-USER']],
        fix02dSession($app, $appUser),
    )->assertCreated()->json('data.id');

    $record = Record::query()->findOrFail($id);

    // The owner default writes the app user's id into the explicit app-user key.
    expect($record->acl['read']['app_users'])->toBe([$appUser->id]);

    expect($record->canUserRead($dashboardUser, $app))->toBeFalse();

    $index = $this->actingAs($dashboardUser, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records")
        ->assertOk();

    expect($index->getContent())->not->toContain('PRIVATE-TO-APP-USER');

    $this->actingAs($dashboardUser, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records/{$record->id}")
        ->assertForbidden();
});

test('a colliding dashboard member cannot write an app users record', function (): void {
    [$app, $collection, $dashboardUser, $appUser] = fix02dCollision([
        Permission::CollectionsRead, Permission::RecordsRead, Permission::RecordsUpdate,
    ]);

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'created_by' => $appUser->id,
        'data' => ['title' => 'owned'],
        'acl' => ['read' => ['users' => [$appUser->id]], 'write' => ['users' => [$appUser->id]]],
    ]);

    expect($record->canUserWrite($dashboardUser, $app))->toBeFalse();
});

test('a colliding app user is not matched by a dashboard grant', function (): void {
    [$app, $collection, $dashboardUser, $appUser] = fix02dCollision();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'created_by' => null,
        'data' => ['title' => 'MEANT-FOR-DASHBOARD'],
        'acl' => ['read' => ['dashboard_users' => [$dashboardUser->id]]],
    ]);

    expect($record->canPrincipalRead(fix02dPrincipal($app, $appUser), $app))->toBeFalse()
        ->and($record->canUserRead($dashboardUser, $app))->toBeTrue();
});

/*
|--------------------------------------------------------------------------
| Field ACL carries the same collision
|--------------------------------------------------------------------------
*/

test('a field grant for one principal type does not apply to the other', function (): void {
    [$app, $collection, $dashboardUser, $appUser] = fix02dCollision();

    $appUserScoped = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 't', 'salary' => 'SECRET'],
        'acl' => ['field_access' => ['hidden_fields' => ['app_users' => [(string) $appUser->id => ['salary']]]]],
    ]);

    expect($appUserScoped->getHiddenFieldsForPrincipal(fix02dPrincipal($app, $appUser), $app))->toBe(['salary'])
        ->and($appUserScoped->getHiddenFieldsForUser($dashboardUser, $app))->toBe([]);

    $dashboardScoped = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 't', 'salary' => 'SECRET'],
        'acl' => ['field_access' => ['hidden_fields' => ['dashboard_users' => [(string) $dashboardUser->id => ['salary']]]]],
    ]);

    expect($dashboardScoped->getHiddenFieldsForUser($dashboardUser, $app))->toBe(['salary'])
        ->and($dashboardScoped->getHiddenFieldsForPrincipal(fix02dPrincipal($app, $appUser), $app))->toBe([]);
});

test('readonly fields are separated the same way', function (): void {
    [$app, $collection, $dashboardUser, $appUser] = fix02dCollision();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 't', 'status' => 'approved'],
        'acl' => ['field_access' => ['readonly_fields' => ['app_users' => [(string) $appUser->id => ['status']]]]],
    ]);

    expect($record->getReadonlyFieldsForPrincipal(fix02dPrincipal($app, $appUser), $app))->toBe(['status'])
        ->and($record->getReadonlyFieldsForUser($dashboardUser, $app))->toBe([]);
});

/*
|--------------------------------------------------------------------------
| Legacy `users` entries fail closed
|--------------------------------------------------------------------------
*/

test('a legacy users entry grants neither principal type', function (): void {
    [$app, $collection, $dashboardUser, $appUser] = fix02dCollision();

    // created_by null: nothing but the ambiguous key could grant this record.
    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'created_by' => null,
        'data' => ['title' => 'legacy'],
        'acl' => ['read' => ['users' => [$appUser->id]], 'write' => ['users' => [$appUser->id]]],
    ]);

    $principal = fix02dPrincipal($app, $appUser);

    expect($record->canPrincipalRead($principal, $app))->toBeFalse()
        ->and($record->canPrincipalWrite($principal, $app))->toBeFalse()
        ->and($record->canUserRead($dashboardUser, $app))->toBeFalse()
        ->and($record->canUserWrite($dashboardUser, $app))->toBeFalse();
});

test('a legacy users entry is denied over the API for both principal types', function (): void {
    [$app, $collection, $dashboardUser, $appUser] = fix02dCollision();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'created_by' => null,
        'data' => ['title' => 'LEGACY-AMBIGUOUS'],
        'acl' => ['read' => ['users' => [$appUser->id]]],
    ]);

    $url = "/api/apps/{$app->id}/collections/{$collection->id}/records";

    $this->getJson("{$url}/{$record->id}", fix02dSession($app, $appUser))->assertNotFound();
    $this->actingAs($dashboardUser, 'sanctum')->getJson("{$url}/{$record->id}")->assertForbidden();

    expect($this->getJson($url, fix02dSession($app, $appUser))->getContent())
        ->not->toContain('LEGACY-AMBIGUOUS');
    expect($this->actingAs($dashboardUser, 'sanctum')->getJson($url)->getContent())
        ->not->toContain('LEGACY-AMBIGUOUS');
});

test('a legacy field_access entry redacts for BOTH principal types', function (): void {
    [$app, $collection, $dashboardUser, $appUser] = fix02dCollision();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 't', 'salary' => 'SECRET'],
        'acl' => [
            'field_access' => [
                'hidden_fields' => ['users' => [(string) $appUser->id => ['salary']]],
                'readonly_fields' => ['users' => [(string) $appUser->id => ['status']]],
            ],
        ],
    ]);

    // Restrictions are not grants (FIX-02D.1). Making the ambiguous key name nobody here
    // removed a redaction and exposed the field, so it applies to both id spaces instead.
    expect($record->getHiddenFieldsForPrincipal(fix02dPrincipal($app, $appUser), $app))->toBe(['salary'])
        ->and($record->getHiddenFieldsForUser($dashboardUser, $app))->toBe(['salary'])
        ->and($record->getReadonlyFieldsForPrincipal(fix02dPrincipal($app, $appUser), $app))->toBe(['status'])
        ->and($record->getReadonlyFieldsForUser($dashboardUser, $app))->toBe(['status']);
});

test('an owner-scoped record survives a legacy ACL because ownership is not in the ACL', function (): void {
    [$app, $collection, , $appUser] = fix02dCollision();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'created_by' => $appUser->id,
        'data' => ['title' => 'mine'],
        'acl' => ['read' => ['users' => [$appUser->id]], 'write' => ['users' => [$appUser->id]]],
    ]);

    $principal = fix02dPrincipal($app, $appUser);

    expect($record->canPrincipalRead($principal, $app))->toBeTrue()
        ->and($record->canPrincipalWrite($principal, $app))->toBeTrue();
});

test('an explicit app_users entry is what restores a legacy grant', function (): void {
    [$app, $collection, $dashboardUser, $appUser] = fix02dCollision();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'created_by' => null,
        'data' => ['title' => 'explicit'],
        'acl' => ['read' => ['app_users' => [$appUser->id]], 'write' => ['app_users' => [$appUser->id]]],
    ]);

    $principal = fix02dPrincipal($app, $appUser);

    expect($record->canPrincipalRead($principal, $app))->toBeTrue()
        ->and($record->canPrincipalWrite($principal, $app))->toBeTrue()
        ->and($record->canUserRead($dashboardUser, $app))->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| Preserved behaviour
|--------------------------------------------------------------------------
*/

test('public read is unaffected for both principal types', function (): void {
    [$app, $collection, $dashboardUser, $appUser] = fix02dCollision();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'announcement'],
        'acl' => ['read' => ['public' => true]],
    ]);

    expect($record->canPrincipalRead(fix02dPrincipal($app, $appUser), $app))->toBeTrue()
        ->and($record->canUserRead($dashboardUser, $app))->toBeTrue();
});

test('the app owner still reaches records regardless of ACL', function (): void {
    [$app, $collection, , $appUser] = fix02dCollision();
    $owner = User::query()->findOrFail($app->owner_id);

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'x'],
        'acl' => ['read' => ['app_users' => [$appUser->id]], 'write' => ['app_users' => [$appUser->id]]],
    ]);

    expect($record->canUserRead($owner, $app))->toBeTrue()
        ->and($record->canUserWrite($owner, $app))->toBeTrue();
});

test('the owner-only default still works for its creator', function (): void {
    [$app, $collection, , $appUser] = fix02dCollision();

    $id = $this->postJson(
        "/api/apps/{$app->id}/collections/{$collection->id}/records",
        ['data' => ['title' => 'mine']],
        fix02dSession($app, $appUser),
    )->assertCreated()->json('data.id');

    $record = Record::query()->findOrFail($id);
    $headers = fix02dSession($app, $appUser);

    $this->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records/{$record->id}", $headers)
        ->assertOk();
    $this->putJson("/api/apps/{$app->id}/collections/{$collection->id}/records/{$record->id}",
        ['data' => ['title' => 'edited']], $headers)->assertOk();
});

test('a master key still reaches everything', function (): void {
    [$app, $collection, , $appUser] = fix02dCollision();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'x'],
        'acl' => ['read' => ['app_users' => [$appUser->id]]],
    ]);

    $master = new PrincipalDTO(type: 'key', appId: $app->id, isMasterKey: true);

    expect($record->canPrincipalRead($master, $app))->toBeTrue();
});

/*
|--------------------------------------------------------------------------
| Cross-app
|--------------------------------------------------------------------------
*/

test('an app user from another app is not matched by a colliding id', function (): void {
    [$app, $collection, , $appUser] = fix02dCollision();
    [$otherApp] = fix02dCollision();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'x'],
        'acl' => ['read' => ['app_users' => [$appUser->id]], 'write' => ['app_users' => [$appUser->id]]],
    ]);

    // Same numeric id, different app.
    $foreign = new PrincipalDTO(type: 'app_user', appId: $otherApp->id, appUserId: $appUser->id);

    expect($record->canPrincipalWrite($foreign, $app))->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| The new keys round-trip through the API
|--------------------------------------------------------------------------
*/

test('both explicit keys survive validation instead of being dropped', function (): void {
    [$app, $collection, $dashboardUser, $appUser] = fix02dCollision();

    $id = $this->postJson("/api/apps/{$app->id}/collections/{$collection->id}/records", [
        'data' => ['title' => 'x'],
        'acl' => [
            'read' => [
                'app_users' => [$appUser->id],
                'dashboard_users' => [$dashboardUser->id],
            ],
        ],
    ], fix02dSession($app, $appUser))->assertCreated()->json('data.id');

    $record = Record::query()->findOrFail($id);

    expect($record->acl['read']['app_users'])->toBe([$appUser->id])
        ->and($record->acl['read']['dashboard_users'])->toBe([$dashboardUser->id]);
});

/*
|--------------------------------------------------------------------------
| Files never shared the collision, and still do not
|--------------------------------------------------------------------------
*/

test('file ACLs accept both the legacy and explicit app-user keys', function (): void {
    [$app, , , $appUser] = fix02dCollision();
    $stranger = AppUser::factory()->create(['app_id' => $app->id]);

    $legacy = File::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $stranger->id,
        'acl' => ['read' => ['users' => [$appUser->id]]],
    ]);
    $explicit = File::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $stranger->id,
        'acl' => ['read' => ['app_users' => [$appUser->id]]],
    ]);

    expect($legacy->canAppUserRead($appUser->id))->toBeTrue()
        ->and($explicit->canAppUserRead($appUser->id))->toBeTrue()
        ->and($explicit->canAppUserRead($stranger->id))->toBeTrue();
});

/*
|--------------------------------------------------------------------------
| A malformed field_access entry must not take the request down
|--------------------------------------------------------------------------
*/

test('a non-array field_access entry is ignored rather than throwing', function (): void {
    [$app, $collection, $dashboardUser, $appUser] = fix02dCollision();

    // `acl.field_access` is validated only as an array, so its leaves are whatever was
    // stored. A string where a field list belongs used to reach array_merge().
    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 't', 'salary' => 'SECRET'],
        'acl' => [
            'read' => ['app_users' => [$appUser->id], 'dashboard_users' => [$dashboardUser->id]],
            'field_access' => [
                'hidden_fields' => [
                    'dashboard_users' => [(string) $dashboardUser->id => 'salary'],
                    'app_users' => [(string) $appUser->id => 'salary'],
                ],
                'readonly_fields' => [
                    'dashboard_users' => [(string) $dashboardUser->id => 'status'],
                    'app_users' => [(string) $appUser->id => 'status'],
                ],
            ],
        ],
    ]);

    expect($record->getHiddenFieldsForUser($dashboardUser, $app))->toBe([])
        ->and($record->getReadonlyFieldsForUser($dashboardUser, $app))->toBe([])
        ->and($record->getHiddenFieldsForPrincipal(fix02dPrincipal($app, $appUser), $app))->toBe([])
        ->and($record->getReadonlyFieldsForPrincipal(fix02dPrincipal($app, $appUser), $app))->toBe([]);

    $url = "/api/apps/{$app->id}/collections/{$collection->id}/records/{$record->id}";

    $this->actingAs($dashboardUser, 'sanctum')->getJson($url)->assertOk();
    $this->getJson($url, fix02dSession($app, $appUser))->assertOk();
});
