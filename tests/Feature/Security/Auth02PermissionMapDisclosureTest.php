<?php

use App\Enums\AppKeyType;
use App\Enums\Permission;
use App\Models\User;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppRole;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;

/**
 * AUTH-02 — the collection permission maps go only to callers who may change them.
 *
 * `AppPolicy::view` is satisfied by app membership; changing a collection takes
 * `app.update`. The maps say which collections are server-only and exactly what the open
 * ones allow, so the wider audience must not see them — a read-only member reading the
 * collections listing was getting the whole target list.
 */
function auth02App(): array
{
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);

    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'entitlements',
        'app_user_permissions' => ['read' => true],
        'public_key_permissions' => ['read' => true],
    ]);

    return [$owner, $app, $collection];
}

/**
 * A member whose role carries exactly $permissions and nothing else.
 *
 * Permissions are stored as a keyed map, not a list, and creating an app seeds the
 * system roles — so the role is upserted rather than created blind.
 *
 * @param  array<int, Permission>  $permissions
 */
function auth02Member(App $app, array $permissions, string $slug): User
{
    $user = User::factory()->create();

    AppRole::query()->updateOrCreate(
        ['app_id' => $app->id, 'slug' => $slug],
        [
            'name' => ucfirst(str_replace('-', ' ', $slug)),
            'permissions' => array_fill_keys(
                array_map(fn (Permission $p): string => $p->value, $permissions),
                true,
            ),
            'is_system' => false,
        ],
    );

    $app->users()->attach($user->id, ['role' => $slug]);

    return $user;
}

/*
|--------------------------------------------------------------------------
| Dashboard members
|--------------------------------------------------------------------------
*/

test('a read-only member cannot see the permission maps in the listing', function (): void {
    [, $app] = auth02App();
    $viewer = auth02Member($app, [Permission::CollectionsRead], 'viewer');

    $response = $this->actingAs($viewer, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections")
        ->assertOk();

    // The collection itself is still visible — membership is enough for that.
    expect($response->json('data'))->toHaveCount(1)
        ->and($response->json('data.0.name'))->toBe('entitlements');

    $response->assertJsonMissingPath('data.0.app_user_permissions')
        ->assertJsonMissingPath('data.0.public_key_permissions');
});

test('a read-only member cannot see the permission maps on show', function (): void {
    [, $app, $collection] = auth02App();
    $viewer = auth02Member($app, [Permission::CollectionsRead], 'viewer');

    $this->actingAs($viewer, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}")
        ->assertOk()
        ->assertJsonPath('data.name', 'entitlements')
        ->assertJsonMissingPath('data.app_user_permissions')
        ->assertJsonMissingPath('data.public_key_permissions');
});

test('a member who may update the app does see the permission maps', function (): void {
    [, $app, $collection] = auth02App();
    $admin = auth02Member($app, [
        Permission::AppUpdate,
        Permission::CollectionsRead,
    ], 'app-admin');

    $this->actingAs($admin, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}")
        ->assertOk()
        ->assertJsonPath('data.app_user_permissions.read', true)
        ->assertJsonPath('data.public_key_permissions.read', true);
});

test('the app owner sees the permission maps', function (): void {
    [$owner, $app, $collection] = auth02App();

    $this->actingAs($owner, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}")
        ->assertOk()
        ->assertJsonPath('data.app_user_permissions.read', true);
});

test('a member with every collection permission but not app.update still cannot see them', function (): void {
    [, $app, $collection] = auth02App();

    // collections.update governs the collection's schema; app.update governs the app,
    // and that is what guards changing who may reach a collection.
    $editor = auth02Member($app, [
        Permission::CollectionsRead,
        Permission::CollectionsCreate,
        Permission::CollectionsUpdate,
        Permission::CollectionsDelete,
    ], 'collection-editor');

    $this->actingAs($editor, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}")
        ->assertOk()
        ->assertJsonMissingPath('data.app_user_permissions')
        ->assertJsonMissingPath('data.public_key_permissions');
});

/*
|--------------------------------------------------------------------------
| The dashboard pages run the same check
|--------------------------------------------------------------------------
*/

test('the collections page does not hand a read-only member the permission maps', function (): void {
    [, $app] = auth02App();
    $viewer = auth02Member($app, [Permission::CollectionsRead], 'viewer');

    // Inertia sets no principal attribute, which is precisely the branch that used to
    // return true outright.
    $body = $this->actingAs($viewer)
        ->get("/apps/{$app->id}/collections")
        ->assertOk()
        ->getContent();

    expect($body)->not->toContain('app_user_permissions')
        ->and($body)->not->toContain('public_key_permissions');
});

test('the collections page still shows them to someone who may change them', function (): void {
    [$owner, $app] = auth02App();

    $body = $this->actingAs($owner)
        ->get("/apps/{$app->id}/collections")
        ->assertOk()
        ->getContent();

    expect($body)->toContain('app_user_permissions');
});

/*
|--------------------------------------------------------------------------
| Client principals
|--------------------------------------------------------------------------
*/

test('a public app key cannot see the permission maps', function (AppKeyType $type): void {
    [, $app] = auth02App();
    $key = AppKey::factory()->ofType($type)->create(['app_id' => $app->id]);

    $response = $this->getJson("/api/apps/{$app->id}/collections", [
        'X-Mozia-App-Key' => $key->key_value,
    ])->assertOk();

    foreach ($response->json('data') as $index => $collection) {
        $response->assertJsonMissingPath("data.{$index}.app_user_permissions")
            ->assertJsonMissingPath("data.{$index}.public_key_permissions");
    }
})->with([
    'javascript key' => AppKeyType::JavascriptKey,
    'client key' => AppKeyType::ClientKey,
    'dotnet key' => AppKeyType::DotnetKey,
]);

test('a secret key that may manage collections sees the permission maps', function (): void {
    [, $app, $collection] = auth02App();
    $key = AppKey::factory()->ofType(AppKeyType::MasterKey)->create(['app_id' => $app->id]);

    $this->getJson("/api/apps/{$app->id}/collections/{$collection->id}", [
        'X-Mozia-App-Key' => $key->key_value,
    ])->assertOk()
        ->assertJsonPath('data.app_user_permissions.read', true);
});

test('a read-only secret key cannot see the permission maps', function (): void {
    [, $app, $collection] = auth02App();
    // The `read` key type holds collections.read but not collections.update.
    $key = AppKey::factory()->ofType(AppKeyType::Read)->create(['app_id' => $app->id]);

    $this->getJson("/api/apps/{$app->id}/collections/{$collection->id}", [
        'X-Mozia-App-Key' => $key->key_value,
    ])->assertOk()
        ->assertJsonMissingPath('data.app_user_permissions')
        ->assertJsonMissingPath('data.public_key_permissions');
});

test('an app user session cannot reach the collection routes at all', function (): void {
    [, $app, $collection] = auth02App();
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);

    $raw = 'mz_session_'.bin2hex(random_bytes(32));
    AppSession::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
        'token_hash' => AppSession::hashToken($raw),
        'expires_at' => now()->addDay(),
    ]);

    $headers = ['X-Mozia-Session-Token' => $raw];

    $this->getJson("/api/apps/{$app->id}/collections", $headers)->assertForbidden();
    $this->getJson("/api/apps/{$app->id}/collections/{$collection->id}", $headers)->assertForbidden();
});

/*
|--------------------------------------------------------------------------
| Cross-app
|--------------------------------------------------------------------------
*/

test('an admin of one app cannot read another apps collections', function (): void {
    [, $appA] = auth02App();
    [, $appB, $collectionB] = auth02App();
    $adminA = auth02Member($appA, [Permission::AppUpdate], 'app-admin');

    $this->actingAs($adminA, 'sanctum')
        ->getJson("/api/apps/{$appB->id}/collections/{$collectionB->id}")
        ->assertForbidden();
});

test('a non-member sees nothing at all', function (): void {
    [, $app, $collection] = auth02App();
    $stranger = User::factory()->create();

    $this->actingAs($stranger, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}")
        ->assertForbidden();
});

/*
|--------------------------------------------------------------------------
| Changing the maps is unchanged, and narrower than viewing
|--------------------------------------------------------------------------
*/

test('a read-only member cannot change the permission maps', function (): void {
    [, $app, $collection] = auth02App();
    $viewer = auth02Member($app, [Permission::CollectionsRead], 'viewer');

    $this->actingAs($viewer, 'sanctum')
        ->putJson("/api/apps/{$app->id}/collections/{$collection->id}", [
            'public_key_permissions' => ['read' => true],
        ])->assertForbidden();

    expect($collection->fresh()->public_key_permissions)->toBe(['read' => true]);
});

test('a member who may update the app can change them', function (): void {
    [, $app, $collection] = auth02App();
    $admin = auth02Member($app, [Permission::AppUpdate], 'app-admin');

    $this->actingAs($admin, 'sanctum')
        ->putJson("/api/apps/{$app->id}/collections/{$collection->id}", [
            'public_key_permissions' => null,
        ])->assertOk();

    expect($collection->fresh()->public_key_permissions)->toBeNull();
});

/*
|--------------------------------------------------------------------------
| The dashboard web routes are app-scoped
|--------------------------------------------------------------------------
*/

test('a member of one app cannot render another apps collection from the dashboard', function (): void {
    [, $appA] = auth02App();
    [, $appB, $collectionB] = auth02App();
    $viewer = auth02Member($appA, [Permission::CollectionsRead], 'viewer-a');

    // `view` is satisfied by membership in app A, so without app scoping the page
    // rendered app B's collection: its name, its whole schema, its record count.
    $this->actingAs($viewer)
        ->get("/apps/{$appA->id}/collections/{$collectionB->id}")
        ->assertNotFound();

    $this->actingAs($viewer)
        ->get("/apps/{$appA->id}/collections/{$collectionB->id}/records")
        ->assertNotFound();
});

test('an app owner cannot render another apps collection either', function (): void {
    [$ownerA, $appA] = auth02App();
    [, , $collectionB] = auth02App();

    $this->actingAs($ownerA)
        ->get("/apps/{$appA->id}/collections/{$collectionB->id}")
        ->assertNotFound();
});

test('the dashboard still renders a collection that belongs to the app', function (): void {
    [$owner, $app, $collection] = auth02App();

    $this->actingAs($owner)
        ->get("/apps/{$app->id}/collections/{$collection->id}")
        ->assertOk();
});

/*
|--------------------------------------------------------------------------
| The remaining branches of the check
|--------------------------------------------------------------------------
*/

test('a super admin sees the permission maps', function (): void {
    [, $app, $collection] = auth02App();
    $superAdmin = User::factory()->create(['is_super_admin' => true]);

    // Reaches the maps through Gate::before rather than AppPolicy::update.
    $this->actingAs($superAdmin, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}")
        ->assertOk()
        ->assertJsonPath('data.app_user_permissions.read', true);
});

test('the records page withholds the maps from a read-only member', function (): void {
    [, $app, $collection] = auth02App();
    $viewer = auth02Member($app, [Permission::CollectionsRead, Permission::RecordsRead], 'viewer');

    // This page renders CollectionResource too, and was equally exposed.
    $body = $this->actingAs($viewer)
        ->get("/apps/{$app->id}/collections/{$collection->id}/records")
        ->assertOk()
        ->getContent();

    expect($body)->not->toContain('app_user_permissions')
        ->and($body)->not->toContain('public_key_permissions');
});

test('the records page still shows them to someone who may change them', function (): void {
    [$owner, $app, $collection] = auth02App();

    $body = $this->actingAs($owner)
        ->get("/apps/{$app->id}/collections/{$collection->id}/records")
        ->assertOk()
        ->getContent();

    expect($body)->toContain('app_user_permissions');
});
