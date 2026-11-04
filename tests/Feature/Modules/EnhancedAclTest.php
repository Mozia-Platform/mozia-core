<?php

use App\Enums\AppKeyType;
use App\Enums\Permission;
use App\Models\User;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppRole;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/*
|--------------------------------------------------------------------------
| Default System Roles
|--------------------------------------------------------------------------
*/

test('default system roles are seeded when an app is created', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $roles = $app->roles;

    expect($roles)->toHaveCount(3);
    expect($roles->pluck('slug')->sort()->values()->all())->toBe(['admin', 'editor', 'viewer']);
    expect($roles->where('is_system', true)->count())->toBe(3);
});

test('admin system role has all permissions', function () {
    $app = App::factory()->create();
    $adminRole = $app->roles()->where('slug', 'admin')->first();

    expect($adminRole->hasPermission(Permission::AppUpdate))->toBeTrue();
    expect($adminRole->hasPermission(Permission::AppDelete))->toBeTrue();
    expect($adminRole->hasPermission(Permission::MembersManage))->toBeTrue();
    expect($adminRole->hasPermission(Permission::RolesManage))->toBeTrue();
    expect($adminRole->hasPermission(Permission::RecordsCreate))->toBeTrue();
    expect($adminRole->hasPermission(Permission::ApikeysManage))->toBeTrue();
});

test('viewer system role has only read permissions', function () {
    $app = App::factory()->create();
    $viewerRole = $app->roles()->where('slug', 'viewer')->first();

    expect($viewerRole->hasPermission(Permission::CollectionsRead))->toBeTrue();
    expect($viewerRole->hasPermission(Permission::RecordsRead))->toBeTrue();
    expect($viewerRole->hasPermission(Permission::FilesRead))->toBeTrue();
    expect($viewerRole->hasPermission(Permission::AnalyticsRead))->toBeTrue();

    expect($viewerRole->hasPermission(Permission::RecordsCreate))->toBeFalse();
    expect($viewerRole->hasPermission(Permission::CollectionsCreate))->toBeFalse();
    expect($viewerRole->hasPermission(Permission::FilesUpload))->toBeFalse();
    expect($viewerRole->hasPermission(Permission::AppUpdate))->toBeFalse();
    expect($viewerRole->hasPermission(Permission::RolesManage))->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| Role CRUD API Tests
|--------------------------------------------------------------------------
*/

test('admin can list roles for an app', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    AppRole::factory()->withPermissions(['records.read' => true])->create([
        'app_id' => $app->id,
        'name' => 'Custom',
        'slug' => 'custom',
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/roles");

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonCount(4, 'data');
});

test('admin can create a custom role', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/roles", [
            'name' => 'Content Manager',
            'slug' => 'content-manager',
            'permissions' => [
                'collections.read' => true,
                'records.create' => true,
                'records.read' => true,
                'records.update' => true,
                'files.upload' => true,
                'files.read' => true,
            ],
        ]);

    $response->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.name', 'Content Manager')
        ->assertJsonPath('data.slug', 'content-manager')
        ->assertJsonPath('data.is_system', false);

    $this->assertDatabaseHas('app_roles', [
        'app_id' => $app->id,
        'slug' => 'content-manager',
    ]);
});

test('admin can update a custom role', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $role = AppRole::factory()->withPermissions(['records.read' => true])->create([
        'app_id' => $app->id,
        'name' => 'Old Name',
        'slug' => 'old-name',
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->putJson("/api/apps/{$app->id}/roles/{$role->id}", [
            'name' => 'Updated Name',
            'permissions' => [
                'records.read' => true,
                'records.create' => true,
            ],
        ]);

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.name', 'Updated Name');
});

test('system role permissions are merged on update', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $editorRole = $app->roles()->where('slug', 'editor')->first();

    $response = $this->actingAs($user, 'sanctum')
        ->putJson("/api/apps/{$app->id}/roles/{$editorRole->id}", [
            'permissions' => [
                'files.delete' => true,
            ],
        ]);

    $response->assertOk()
        ->assertJsonPath('success', true);

    $editorRole->refresh();
    expect($editorRole->hasPermission('files.delete'))->toBeTrue();
    expect($editorRole->hasPermission(Permission::RecordsRead))->toBeTrue();
    expect($editorRole->hasPermission(Permission::CollectionsRead))->toBeTrue();
});

test('admin can delete a custom role', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $role = AppRole::factory()->create([
        'app_id' => $app->id,
        'slug' => 'deleteable',
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->deleteJson("/api/apps/{$app->id}/roles/{$role->id}");

    $response->assertOk()
        ->assertJsonPath('success', true);

    $this->assertDatabaseMissing('app_roles', ['id' => $role->id]);
});

test('cannot delete a system role', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $adminRole = $app->roles()->where('slug', 'admin')->first();

    $response = $this->actingAs($user, 'sanctum')
        ->deleteJson("/api/apps/{$app->id}/roles/{$adminRole->id}");

    $response->assertUnprocessable()
        ->assertJsonPath('success', false);

    $this->assertDatabaseHas('app_roles', ['id' => $adminRole->id]);
});

test('viewer cannot manage roles', function () {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($viewer->id, ['role' => 'viewer']);

    $response = $this->actingAs($viewer, 'sanctum')
        ->getJson("/api/apps/{$app->id}/roles");

    $response->assertForbidden();
});

test('deleting a custom role reassigns its users to viewer', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);

    $role = AppRole::factory()->create([
        'app_id' => $app->id,
        'slug' => 'content-manager',
    ]);
    $app->users()->attach($member->id, ['role' => 'content-manager']);

    $this->actingAs($owner, 'sanctum')
        ->deleteJson("/api/apps/{$app->id}/roles/{$role->id}")
        ->assertOk();

    $pivot = $app->users()->where('user_id', $member->id)->first()->pivot;
    expect($pivot->role)->toBe('viewer');
});

/*
|--------------------------------------------------------------------------
| Permission-Based Policy Enforcement
|--------------------------------------------------------------------------
*/

test('user with custom role can access permitted resources', function () {
    $owner = User::factory()->create();
    $customUser = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);

    AppRole::factory()->withPermissions([
        'collections.read' => true,
        'records.read' => true,
    ])->create(['app_id' => $app->id, 'slug' => 'reader-plus']);

    $app->users()->attach($customUser->id, ['role' => 'reader-plus']);

    $collection = Collection::factory()->create(['app_id' => $app->id]);
    Record::factory()->count(2)->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
    ]);

    $response = $this->actingAs($customUser, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records");

    $response->assertOk()
        ->assertJsonCount(2, 'data');
});

test('user with custom role is blocked from unpermitted actions', function () {
    $owner = User::factory()->create();
    $customUser = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);

    AppRole::factory()->withPermissions([
        'collections.read' => true,
        'records.read' => true,
    ])->create(['app_id' => $app->id, 'slug' => 'reader-plus']);

    $app->users()->attach($customUser->id, ['role' => 'reader-plus']);
    $collection = Collection::factory()->create(['app_id' => $app->id]);

    $response = $this->actingAs($customUser, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections/{$collection->id}/records", [
            'data' => ['title' => 'Blocked'],
        ]);

    $response->assertForbidden();
});

test('app owner always has all permissions', function () {
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);

    expect($app->userHasPermission($owner, Permission::AppUpdate))->toBeTrue();
    expect($app->userHasPermission($owner, Permission::AppDelete))->toBeTrue();
    expect($app->userHasPermission($owner, Permission::ApikeysManage))->toBeTrue();
    expect($app->userHasPermission($owner, Permission::RolesManage))->toBeTrue();
});

test('super admin bypasses all permission checks', function () {
    $superAdmin = User::factory()->superAdmin()->create();
    $app = App::factory()->create();

    $response = $this->actingAs($superAdmin, 'sanctum')
        ->getJson("/api/apps/{$app->id}");

    $response->assertOk();
});

test('permission check works for custom role', function () {
    $owner = User::factory()->create();
    $customUser = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);

    AppRole::factory()->withPermissions([
        'collections.read' => true,
        'collections.create' => true,
        'records.read' => true,
    ])->create(['app_id' => $app->id, 'slug' => 'writer']);

    $app->users()->attach($customUser->id, ['role' => 'writer']);

    expect($app->userHasPermission($customUser, Permission::CollectionsRead))->toBeTrue();
    expect($app->userHasPermission($customUser, Permission::CollectionsCreate))->toBeTrue();
    expect($app->userHasPermission($customUser, Permission::RecordsRead))->toBeTrue();
    expect($app->userHasPermission($customUser, Permission::AppUpdate))->toBeFalse();
    expect($app->userHasPermission($customUser, Permission::ApikeysManage))->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| Field-Level ACL: Hidden Fields
|--------------------------------------------------------------------------
*/

test('hidden fields are stripped from record response for viewer', function () {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($viewer->id, ['role' => 'viewer']);

    $collection = Collection::factory()->create(['app_id' => $app->id]);
    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => [
            'title' => 'Public Title',
            'internal_notes' => 'Secret internal data',
            'status' => 'published',
        ],
        'acl' => [
            'field_access' => [
                'hidden_fields' => [
                    'roles' => [
                        'viewer' => ['internal_notes'],
                    ],
                ],
            ],
        ],
    ]);

    $response = $this->actingAs($viewer, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records/{$record->id}");

    $response->assertOk();
    $data = $response->json('data.data');

    expect($data)->toHaveKey('title');
    expect($data)->toHaveKey('status');
    expect($data)->not->toHaveKey('internal_notes');
});

test('owner sees all fields including hidden ones', function () {
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);

    $collection = Collection::factory()->create(['app_id' => $app->id]);
    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => [
            'title' => 'Public Title',
            'internal_notes' => 'Secret internal data',
        ],
        'acl' => [
            'field_access' => [
                'hidden_fields' => [
                    'roles' => [
                        'viewer' => ['internal_notes'],
                    ],
                ],
            ],
        ],
    ]);

    $response = $this->actingAs($owner, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records/{$record->id}");

    $response->assertOk();
    $data = $response->json('data.data');

    expect($data)->toHaveKey('title');
    expect($data)->toHaveKey('internal_notes');
});

test('hidden fields can be set per user id', function () {
    $owner = User::factory()->create();
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($user->id, ['role' => 'editor']);

    $collection = Collection::factory()->create(['app_id' => $app->id]);
    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => [
            'title' => 'Hello',
            'secret' => 'Hidden from this user',
        ],
        'acl' => [
            'field_access' => [
                'hidden_fields' => [
                    'dashboard_users' => [
                        (string) $user->id => ['secret'],
                    ],
                ],
            ],
        ],
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records/{$record->id}");

    $response->assertOk();
    $data = $response->json('data.data');

    expect($data)->toHaveKey('title');
    expect($data)->not->toHaveKey('secret');
});

/*
|--------------------------------------------------------------------------
| Field-Level ACL: Readonly Fields
|--------------------------------------------------------------------------
*/

test('readonly fields are silently stripped from updates', function () {
    $owner = User::factory()->create();
    $editor = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($editor->id, ['role' => 'editor']);

    $collection = Collection::factory()->create(['app_id' => $app->id]);
    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => [
            'title' => 'Original',
            'status' => 'published',
            'content' => 'Original content',
        ],
        'acl' => [
            'field_access' => [
                'readonly_fields' => [
                    'roles' => [
                        'editor' => ['status'],
                    ],
                ],
            ],
        ],
    ]);

    $response = $this->actingAs($editor, 'sanctum')
        ->putJson("/api/apps/{$app->id}/collections/{$collection->id}/records/{$record->id}", [
            'data' => [
                'title' => 'Updated Title',
                'status' => 'draft',
                'content' => 'Updated content',
            ],
        ]);

    $response->assertOk();

    $record->refresh();
    expect($record->data['title'])->toBe('Updated Title');
    expect($record->data['content'])->toBe('Updated content');
    expect($record->data['status'])->toBe('published');
});

test('owner can update readonly fields', function () {
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);

    $collection = Collection::factory()->create(['app_id' => $app->id]);
    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => [
            'title' => 'Original',
            'status' => 'published',
        ],
        'acl' => [
            'field_access' => [
                'readonly_fields' => [
                    'roles' => [
                        'editor' => ['status'],
                    ],
                ],
            ],
        ],
    ]);

    $response = $this->actingAs($owner, 'sanctum')
        ->putJson("/api/apps/{$app->id}/collections/{$collection->id}/records/{$record->id}", [
            'data' => [
                'status' => 'draft',
            ],
        ]);

    $response->assertOk();

    $record->refresh();
    expect($record->data['status'])->toBe('draft');
});

/*
|--------------------------------------------------------------------------
| Record ACL with Custom Roles
|--------------------------------------------------------------------------
*/

test('record ACL supports custom role slugs for read', function () {
    $owner = User::factory()->create();
    $customUser = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);

    AppRole::factory()->withPermissions([
        'collections.read' => true,
        'records.read' => true,
    ])->create(['app_id' => $app->id, 'slug' => 'moderator']);

    $app->users()->attach($customUser->id, ['role' => 'moderator']);

    $collection = Collection::factory()->create(['app_id' => $app->id]);
    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'acl' => [
            'read' => ['roles' => ['moderator']],
        ],
    ]);

    $response = $this->actingAs($customUser, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records/{$record->id}");

    $response->assertOk();
});

test('record ACL denies user with wrong custom role', function () {
    $owner = User::factory()->create();
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);

    AppRole::factory()->withPermissions([
        'collections.read' => true,
        'records.read' => true,
    ])->create(['app_id' => $app->id, 'slug' => 'intern']);

    $app->users()->attach($user->id, ['role' => 'intern']);

    $collection = Collection::factory()->create(['app_id' => $app->id]);
    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'acl' => [
            'read' => ['roles' => ['moderator']],
        ],
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records/{$record->id}");

    $response->assertForbidden();
});

/*
|--------------------------------------------------------------------------
| API Key Granular Scopes (unified app_keys)
|--------------------------------------------------------------------------
*/

test('api key with scopes is restricted to those scopes', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $collection = Collection::factory()->create(['app_id' => $app->id]);
    Record::factory()->count(2)->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
    ]);

    $appKey = AppKey::factory()->ofType(AppKeyType::Write)->create([
        'app_id' => $app->id,
        'scopes' => ['records.read'],
    ]);

    $response = $this->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records", [
        'X-Mozia-Api-Key' => $appKey->key_value,
    ]);
    $response->assertOk();

    $response = $this->postJson("/api/apps/{$app->id}/collections/{$collection->id}/records", [
        'data' => ['title' => 'Blocked'],
    ], [
        'X-Mozia-Api-Key' => $appKey->key_value,
    ]);
    $response->assertForbidden()
        ->assertJsonPath('message', 'This API key does not have the required scope: records.create.');
});

test('api key without scopes uses type-based restriction only', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $collection = Collection::factory()->create(['app_id' => $app->id]);

    $appKey = AppKey::factory()->ofType(AppKeyType::Write)->create([
        'app_id' => $app->id,
        'scopes' => null,
    ]);

    $response = $this->postJson("/api/apps/{$app->id}/collections/{$collection->id}/records", [
        'data' => ['title' => 'Allowed'],
    ], [
        'X-Mozia-Api-Key' => $appKey->key_value,
    ]);
    $response->assertCreated();
});

test('api key with scopes can be created via API', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys", [
            'key_type' => AppKeyType::Write->value,
            'scopes' => ['records.read', 'records.create', 'collections.read'],
        ]);

    $response->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.key.key_type', 'write')
        ->assertJsonPath('data.key.scopes', ['records.read', 'records.create', 'collections.read']);
});

test('invalid scope is rejected during api key creation', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys", [
            'key_type' => AppKeyType::Write->value,
            'scopes' => ['records.read', 'invalid.scope'],
        ]);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['scopes.1']);
});

/*
|--------------------------------------------------------------------------
| Permission Enum Helpers
|--------------------------------------------------------------------------
*/

test('permission values returns all permission strings', function () {
    $values = Permission::values();

    expect($values)->toContain('app.update');
    expect($values)->toContain('records.create');
    expect($values)->toContain('apikeys.manage');
    expect($values)->toContain('roles.manage');
    expect(count($values))->toBeGreaterThan(15);
});

test('permission grouped returns categories for ui', function () {
    $grouped = Permission::grouped();

    expect($grouped)->toHaveKey('App');
    expect($grouped)->toHaveKey('Members');
    expect($grouped)->toHaveKey('Roles');
    expect($grouped)->toHaveKey('Collections');
    expect($grouped)->toHaveKey('Records');
    expect($grouped)->toHaveKey('Files');
    expect($grouped)->toHaveKey('Analytics');
    expect($grouped)->toHaveKey('API Keys');
});

test('admin defaults includes all permissions', function () {
    $defaults = Permission::adminDefaults();

    foreach (Permission::cases() as $permission) {
        expect($defaults[$permission->value] ?? false)->toBeTrue();
    }
});

test('viewer defaults only includes read permissions', function () {
    $defaults = Permission::viewerDefaults();

    expect($defaults[Permission::CollectionsRead->value] ?? false)->toBeTrue();
    expect($defaults[Permission::RecordsRead->value] ?? false)->toBeTrue();
    expect($defaults[Permission::FilesRead->value] ?? false)->toBeTrue();
    expect($defaults[Permission::AnalyticsRead->value] ?? false)->toBeTrue();

    expect($defaults)->not->toHaveKey(Permission::RecordsCreate->value);
    expect($defaults)->not->toHaveKey(Permission::AppUpdate->value);
});
