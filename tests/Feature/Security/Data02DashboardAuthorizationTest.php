<?php

use App\Enums\Permission;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppRole;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/**
 * DATA-02 — the dashboard is an authorization surface, not a trusted room.
 *
 * Record pages authorized `view` on the App, and `AppPolicy::view` is bare membership.
 * A role carrying no permissions at all therefore browsed every record, every
 * `field_access` map naming other principals, and the full app-user roster with email
 * addresses -- none of which the same person could reach through the API, where
 * `RecordPolicy` has required `records.read` all along.
 *
 * Everything here asserts against the serialized Inertia payload. The page props are
 * the disclosure; whether a component chooses to paint them is not the question.
 */

/** The actual `data-page` payload Inertia serializes into the document. */
function data02Props(TestResponse $response): array
{
    preg_match('/data-page="([^"]*)"/', (string) $response->getContent(), $m);

    return json_decode(html_entity_decode($m[1] ?? '{}', ENT_QUOTES), true)['props'] ?? [];
}

/**
 * @param  array<Permission>  $permissions
 */
function data02Member(App $app, string $slug, array $permissions): User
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

function data02Fixture(): array
{
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);

    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'notes',
        'app_user_permissions' => ['create' => true, 'read' => true, 'update' => true, 'delete' => true],
    ]);

    $appUser = AppUser::factory()->create([
        'app_id' => $app->id, 'name' => 'Ann Roster', 'email' => 'ann@data02.test',
    ]);

    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'created_by' => $appUser->id,
        'data' => ['title' => 'PAGE-TITLE', 'salary' => 'PAGE-SALARY'],
        'acl' => ['read' => ['public' => true], 'field_access' => [
            'hidden_fields' => ['app_users' => [(string) $appUser->id => ['salary']]],
        ]],
    ]);

    return [$app, $collection, $appUser, $owner];
}

function data02Url(App $app, Collection $collection): string
{
    return "/apps/{$app->id}/collections/{$collection->id}/records";
}

/*
|--------------------------------------------------------------------------
| 1. Who may open a record page at all
|--------------------------------------------------------------------------
*/

test('a member with no permissions cannot open the record page', function (): void {
    [$app, $collection] = data02Fixture();
    $nobody = data02Member($app, 'nobody', []);

    $this->actingAs($nobody)->get(data02Url($app, $collection))->assertForbidden();
});

test('a member with no permissions receives no record content at all', function (): void {
    [$app, $collection] = data02Fixture();
    $nobody = data02Member($app, 'nobody', []);

    // The refusal has to be a refusal of the data, not only of the status line: the
    // props were the disclosure, so assert on what the document actually carries.
    $response = $this->actingAs($nobody)->get(data02Url($app, $collection));

    expect(data02Props($response)['records'] ?? null)->toBeNull()
        ->and((string) $response->getContent())->not->toContain('PAGE-TITLE')
        ->and((string) $response->getContent())->not->toContain('hidden_fields');
});

test('a member with collections.read but not records.read cannot browse records', function (): void {
    [$app, $collection] = data02Fixture();
    $member = data02Member($app, 'collections-only', [Permission::CollectionsRead]);

    $this->actingAs($member)->get(data02Url($app, $collection))->assertForbidden();
});

test('a read-only member with records.read may browse records', function (): void {
    [$app, $collection] = data02Fixture();
    $reader = data02Member($app, 'reader', [Permission::RecordsRead]);

    $props = data02Props($this->actingAs($reader)->get(data02Url($app, $collection))->assertOk());

    expect(data_get($props, 'records.data.0.data.title'))->toBe('PAGE-TITLE');
});

test('a record manager may browse records', function (): void {
    [$app, $collection] = data02Fixture();
    $manager = data02Member($app, 'manager', [Permission::RecordsRead, Permission::RecordsUpdate]);

    $this->actingAs($manager)->get(data02Url($app, $collection))->assertOk();
});

test('the app owner may browse records', function (): void {
    [$app, $collection, , $owner] = data02Fixture();

    $this->actingAs($owner)->get(data02Url($app, $collection))->assertOk();
});

test('a super admin who is not a member may browse records', function (): void {
    [$app, $collection] = data02Fixture();
    $admin = User::factory()->create(['is_super_admin' => true]);

    $this->actingAs($admin)->get(data02Url($app, $collection))->assertOk();
});

test('a non-member cannot open the record page', function (): void {
    [$app, $collection] = data02Fixture();
    $stranger = User::factory()->create();

    $this->actingAs($stranger)->get(data02Url($app, $collection))->assertForbidden();
});

test('a records.read member of another app cannot open this record page', function (): void {
    [$app, $collection] = data02Fixture();
    [$other] = data02Fixture();
    $outsider = data02Member($other, 'reader', [Permission::RecordsRead]);

    $this->actingAs($outsider)->get(data02Url($app, $collection))->assertForbidden();
});

/*
|--------------------------------------------------------------------------
| 1b. The same session reaches the API, so the page gate is not the only door
|--------------------------------------------------------------------------
|
| A dashboard browser session authenticates on `/api/...` through Sanctum's web
| guard. `RecordController::index` authorized `view` on the *App* -- which resolves
| to `AppPolicy::view`, i.e. membership -- so closing the page alone would have left
| the identical payload one URL away, ACL map included.
*/

test('a member with no permissions cannot list records over the api', function (): void {
    [$app, $collection] = data02Fixture();
    $nobody = data02Member($app, 'nobody', []);

    $this->actingAs($nobody, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records")
        ->assertForbidden();
});

test('a read-only member may still list records over the api', function (): void {
    [$app, $collection] = data02Fixture();
    $reader = data02Member($app, 'reader', [Permission::RecordsRead]);

    $body = $this->actingAs($reader, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records")
        ->assertOk()->json();

    expect(data_get($body, 'data.0.data.title'))->toBe('PAGE-TITLE');
});

test('a member with no permissions cannot search records', function (): void {
    [$app, $collection] = data02Fixture();
    $nobody = data02Member($app, 'nobody', []);

    $this->actingAs($nobody, 'sanctum')
        ->getJson("/api/apps/{$app->id}/search?q=PAGE")
        ->assertForbidden();
});

test('a read-only member may still search records', function (): void {
    [$app, $collection] = data02Fixture();
    $reader = data02Member($app, 'reader', [Permission::RecordsRead]);

    $this->actingAs($reader, 'sanctum')
        ->getJson("/api/apps/{$app->id}/search?q=PAGE")
        ->assertOk();
});

test('a read-only member receives no acl map over the api either', function (): void {
    [$app, $collection] = data02Fixture();
    $reader = data02Member($app, 'reader', [Permission::RecordsRead]);

    $body = $this->actingAs($reader, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records")
        ->assertOk()->json();

    expect(data_get($body, 'data.0'))->not->toHaveKey('acl')
        ->and(data_get($body, 'data.0'))->not->toHaveKey('created_by');
});

/*
|--------------------------------------------------------------------------
| 2. ACL metadata is management detail
|--------------------------------------------------------------------------
*/

test('a read-only member receives no acl map in the page payload', function (): void {
    [$app, $collection, $appUser] = data02Fixture();
    $reader = data02Member($app, 'reader', [Permission::RecordsRead]);

    $response = $this->actingAs($reader)->get(data02Url($app, $collection))->assertOk();
    $props = data02Props($response);

    expect(data_get($props, 'records.data.0'))->not->toHaveKey('acl')
        ->and(data_get($props, 'records.data.0'))->not->toHaveKey('created_by')
        ->and((string) $response->getContent())->not->toContain('hidden_fields');
});

test('a records.update member receives the acl map', function (): void {
    [$app, $collection, $appUser] = data02Fixture();
    $manager = data02Member($app, 'manager', [Permission::RecordsRead, Permission::RecordsUpdate]);

    $props = data02Props($this->actingAs($manager)->get(data02Url($app, $collection))->assertOk());

    expect(data_get($props, 'records.data.0.acl.field_access.hidden_fields'))->not->toBeNull()
        ->and(data_get($props, 'records.data.0.created_by'))->toBe($appUser->id);
});

test('a records.update member is refused the acl of a record they cannot write', function (): void {
    [$app, $collection, $appUser] = data02Fixture();
    $manager = data02Member($app, 'manager', [Permission::RecordsRead, Permission::RecordsUpdate]);

    // Owner-scoped: the write side names the creating app user and nobody else, so
    // `RecordPolicy::update` refuses this record even though the capability is held.
    Record::factory()->create([
        'app_id' => $app->id, 'collection_id' => $collection->id,
        'created_by' => $appUser->id,
        'data' => ['title' => 'owner-scoped'],
        'acl' => [
            'read' => ['public' => true],
            'write' => ['app_users' => [$appUser->id]],
            'field_access' => ['hidden_fields' => ['app_users' => [(string) $appUser->id => ['secret']]]],
        ],
    ]);

    $props = data02Props($this->actingAs($manager)->get(data02Url($app, $collection))->assertOk());

    $row = collect(data_get($props, 'records.data'))
        ->firstWhere('data.title', 'owner-scoped');

    expect($row)->not->toBeNull()
        ->and($row)->not->toHaveKey('acl')
        ->and($row)->not->toHaveKey('created_by');
});

test('the app owner receives the acl map', function (): void {
    [$app, $collection, , $owner] = data02Fixture();

    $props = data02Props($this->actingAs($owner)->get(data02Url($app, $collection))->assertOk());

    expect(data_get($props, 'records.data.0.acl'))->not->toBeNull();
});

test('a super admin receives the acl map', function (): void {
    [$app, $collection] = data02Fixture();
    $admin = User::factory()->create(['is_super_admin' => true]);

    $props = data02Props($this->actingAs($admin)->get(data02Url($app, $collection))->assertOk());

    expect(data_get($props, 'records.data.0.acl'))->not->toBeNull();
});

/*
|--------------------------------------------------------------------------
| 3. The app-user picker
|--------------------------------------------------------------------------
*/

test('the app user picker does not publish email addresses', function (): void {
    [$app, , $appUser] = data02Fixture();
    $people = Collection::factory()->create([
        'app_id' => $app->id, 'name' => 'assignments',
        'app_user_permissions' => ['read' => true],
        'schema' => ['fields' => [
            ['name' => 'title', 'type' => 'string'],
            ['name' => 'assignee', 'type' => 'relation', 'target_collection' => 'app_users', 'mode' => 'one'],
        ]],
    ]);
    $reader = data02Member($app, 'reader', [Permission::RecordsRead]);
    $support = data02Member($app, 'support', [Permission::RecordsRead, Permission::AppUsersRead]);

    $response = $this->actingAs($reader)->get(data02Url($app, $people))->assertOk();
    $props = data02Props($response);

    // DATA-02 removed the address from the label and left the name. AUTH-04 superseded
    // that: a name is personal data too, and `records.read` is not a reason to read the
    // customer's address book -- so without `app_users.read` the picker names nobody.
    expect(data_get($props, 'relationFieldOptions.assignee.options.0.label'))
        ->toBe("App user #{$appUser->id}")
        ->and((string) $response->getContent())->not->toContain('ann@data02.test')
        ->and((string) $response->getContent())->not->toContain('Ann Roster');

    // The grant is what restores the name, which is what keeps the assertion above
    // about authorization rather than about the label being blank for everyone.
    $authorized = $this->actingAs($support)->get(data02Url($app, $people))->assertOk();

    expect(data_get(data02Props($authorized), 'relationFieldOptions.assignee.options.0.label'))
        ->toContain('Ann Roster')
        ->and((string) $authorized->getContent())->not->toContain('ann@data02.test');
});

/*
|--------------------------------------------------------------------------
| 4. What DATA-01 established stays established
|--------------------------------------------------------------------------
*/

test('the page still redacts a field hidden from that dashboard member', function (): void {
    [$app, $collection] = data02Fixture();
    $reader = data02Member($app, 'reader', [Permission::RecordsRead]);

    Record::factory()->create([
        'app_id' => $app->id, 'collection_id' => $collection->id,
        'data' => ['title' => 'other', 'salary' => 'DASH-SECRET'],
        'acl' => ['read' => ['public' => true], 'field_access' => [
            'hidden_fields' => ['dashboard_users' => [(string) $reader->id => ['salary']]],
        ]],
    ]);

    $response = $this->actingAs($reader)->get(data02Url($app, $collection))->assertOk();

    expect((string) $response->getContent())->not->toContain('DASH-SECRET');
});

test('a record the member cannot read is absent from the page payload', function (): void {
    [$app, $collection, $appUser] = data02Fixture();
    $reader = data02Member($app, 'reader', [Permission::RecordsRead]);

    Record::factory()->create([
        'app_id' => $app->id, 'collection_id' => $collection->id,
        'data' => ['title' => 'PRIVATE-TO-ANN'],
        'acl' => ['read' => ['app_users' => [$appUser->id]]],
    ]);

    $response = $this->actingAs($reader)->get(data02Url($app, $collection))->assertOk();

    expect((string) $response->getContent())->not->toContain('PRIVATE-TO-ANN');
});

test('the api contract for an app user principal is unchanged', function (): void {
    [$app, $collection, $appUser] = data02Fixture();

    $raw = 'mz_session_'.bin2hex(random_bytes(16));
    AppSession::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
        'token_hash' => AppSession::hashToken($raw),
        'expires_at' => now()->addDay(),
    ]);

    // The record's own creator still sees its ACL over the API. The dashboard rule
    // added here is a dashboard rule; it must not reach across to the SDK contract.
    $body = $this->withHeaders(['X-Mozia-Session-Token' => $raw])
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records")
        ->assertOk()->json();

    expect(data_get($body, 'data.0.acl.field_access.hidden_fields'))->not->toBeNull()
        ->and(data_get($body, 'data.0.is_owner'))->toBeTrue();
});
