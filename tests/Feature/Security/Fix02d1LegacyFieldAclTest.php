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
use Modules\Records\app\Models\Record;

/**
 * FIX-02D.1 — grant keys and restriction keys fail closed in OPPOSITE directions.
 *
 * FIX-02D made the ambiguous legacy `users` key grant nobody, which is right for
 * `acl.read` / `acl.write`: resolving it would hand access to a stranger sharing the
 * number. Applied unchanged to `field_access`, the same rule silently *removed* a
 * redaction, so a field that had been hidden became visible to a reader who was
 * already authorized for the record. Dropping a restriction is not fail-closed.
 *
 * So a legacy `field_access.*.users` entry applies to BOTH id spaces: whoever it meant
 * is still covered. Over-redaction is the safe error, and it grants nothing.
 */
function fix02d1Fixture(): array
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
        ['name' => 'Member', 'permissions' => [
            Permission::CollectionsRead->value => true,
            Permission::RecordsRead->value => true,
            Permission::RecordsUpdate->value => true,
        ], 'is_system' => false],
    );
    $app->users()->attach($dashboardUser->id, ['role' => 'member']);

    // Same number, different table — the collision FIX-02D was about.
    $made = AppUser::factory()->make(['app_id' => $app->id]);
    $attributes = $made->getAttributes();
    $attributes['id'] = $dashboardUser->id;
    $attributes['created_at'] = now();
    $attributes['updated_at'] = now();
    DB::table('app_users')->insert($attributes);
    $appUser = AppUser::query()->findOrFail($dashboardUser->id);

    return [$app, $collection, $dashboardUser, $appUser];
}

function fix02d1Session(App $app, AppUser $appUser): array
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

function fix02d1Principal(App $app, AppUser $appUser): PrincipalDTO
{
    return new PrincipalDTO(type: 'app_user', appId: $app->id, appUserId: $appUser->id);
}

/*
|--------------------------------------------------------------------------
| A legacy restriction still redacts, for either principal type
|--------------------------------------------------------------------------
*/

test('a legacy hidden_fields entry still hides from both principal types', function (): void {
    [$app, $collection, $dashboardUser, $appUser] = fix02d1Fixture();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'payroll', 'salary' => 'LEAK-CANARY'],
        'acl' => [
            'read' => ['public' => true],
            'field_access' => ['hidden_fields' => ['users' => [(string) $appUser->id => ['salary']]]],
        ],
    ]);

    expect($record->getHiddenFieldsForPrincipal(fix02d1Principal($app, $appUser), $app))->toBe(['salary'])
        ->and($record->getHiddenFieldsForUser($dashboardUser, $app))->toBe(['salary']);
});

test('a legacy readonly_fields entry still freezes for both principal types', function (): void {
    [$app, $collection, $dashboardUser, $appUser] = fix02d1Fixture();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'post', 'status' => 'approved'],
        'acl' => [
            'read' => ['public' => true],
            'field_access' => ['readonly_fields' => ['users' => [(string) $appUser->id => ['status']]]],
        ],
    ]);

    expect($record->getReadonlyFieldsForPrincipal(fix02d1Principal($app, $appUser), $app))->toBe(['status'])
        ->and($record->getReadonlyFieldsForUser($dashboardUser, $app))->toBe(['status']);
});

test('a legacy readonly field is not writable by an app user', function (): void {
    [$app, $collection, , $appUser] = fix02d1Fixture();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'created_by' => $appUser->id,
        'data' => ['title' => 'post', 'status' => 'approved'],
        'acl' => [
            'read' => ['app_users' => [$appUser->id]],
            'write' => ['app_users' => [$appUser->id]],
            'field_access' => ['readonly_fields' => ['users' => [(string) $appUser->id => ['status']]]],
        ],
    ]);

    $this->putJson(
        "/api/apps/{$app->id}/collections/{$collection->id}/records/{$record->id}",
        ['data' => ['title' => 'edited', 'status' => 'escalated']],
        fix02d1Session($app, $appUser),
    )->assertOk();

    expect($record->fresh()->data['status'])->toBe('approved')
        ->and($record->fresh()->data['title'])->toBe('edited');
});

/*
|--------------------------------------------------------------------------
| Every response path that returns record data
|--------------------------------------------------------------------------
*/

test('a legacy hidden field does not leak through show, list or search', function (): void {
    [$app, $collection, , $appUser] = fix02d1Fixture();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'payroll', 'salary' => 'LEAK-CANARY'],
        'acl' => [
            'read' => ['public' => true],
            'field_access' => ['hidden_fields' => ['users' => [(string) $appUser->id => ['salary']]]],
        ],
    ]);

    $headers = fix02d1Session($app, $appUser);
    $base = "/api/apps/{$app->id}/collections/{$collection->id}/records";

    expect($this->getJson("{$base}/{$record->id}", $headers)->assertOk()->getContent())
        ->not->toContain('LEAK-CANARY');
    expect($this->getJson($base, $headers)->assertOk()->getContent())
        ->not->toContain('LEAK-CANARY');

    // Asserted, not guarded: a conditional here would pass silently if search broke.
    $search = $this->getJson("/api/apps/{$app->id}/search?q=payroll", $headers)->assertOk();

    expect($search->getContent())->toContain('payroll')
        ->and($search->getContent())->not->toContain('LEAK-CANARY');
});

test('a legacy hidden field does not leak through a dashboard read', function (): void {
    [$app, $collection, $dashboardUser, $appUser] = fix02d1Fixture();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'payroll', 'salary' => 'LEAK-CANARY'],
        'acl' => [
            'read' => ['public' => true],
            'field_access' => ['hidden_fields' => ['users' => [(string) $appUser->id => ['salary']]]],
        ],
    ]);

    $base = "/api/apps/{$app->id}/collections/{$collection->id}/records";

    expect($this->actingAs($dashboardUser, 'sanctum')->getJson("{$base}/{$record->id}")->assertOk()->getContent())
        ->not->toContain('LEAK-CANARY');
});

test('a relation include redacts the related records own hidden fields', function (): void {
    $app = App::factory()->create();
    $all = ['create' => true, 'read' => true, 'update' => true, 'delete' => true];

    $authors = Collection::factory()->create([
        'app_id' => $app->id, 'name' => 'authors', 'app_user_permissions' => $all,
        'schema' => ['fields' => [['name' => 'title', 'type' => 'string', 'required' => true]]],
    ]);
    $posts = Collection::factory()->create([
        'app_id' => $app->id, 'name' => 'posts', 'app_user_permissions' => $all,
        'schema' => ['fields' => [
            ['name' => 'title', 'type' => 'string', 'required' => true],
            ['name' => 'author', 'type' => 'relation', 'target_collection' => 'authors', 'mode' => 'one'],
        ]],
    ]);

    $user = AppUser::factory()->create(['app_id' => $app->id]);
    $headers = fix02d1Session($app, $user);

    // One typed restriction and one legacy one, so the include covers both.
    $author = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $authors->id,
        'data' => ['title' => 'Author', 'salary' => 'REL-TYPED', 'notes' => 'REL-LEGACY'],
        'acl' => ['read' => ['public' => true], 'field_access' => ['hidden_fields' => [
            'app_users' => [(string) $user->id => ['salary']],
            'users' => [(string) $user->id => ['notes']],
        ]]],
    ]);

    $post = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $posts->id,
        'created_by' => $user->id,
        'data' => ['title' => 'Post', 'author' => $author->id],
        'acl' => ['read' => ['app_users' => [$user->id]], 'write' => ['app_users' => [$user->id]]],
    ]);

    $body = $this->getJson(
        "/api/apps/{$app->id}/collections/{$posts->id}/records/{$post->id}?include=author",
        $headers,
    )->assertOk()->getContent();

    expect($body)->toContain('Author')
        ->and($body)->not->toContain('REL-TYPED')
        ->and($body)->not->toContain('REL-LEGACY');
});

/*
|--------------------------------------------------------------------------
| Typed grants, mixed maps and malformed data
|--------------------------------------------------------------------------
*/

test('a typed entry still restricts only its own id space', function (): void {
    [$app, $collection, $dashboardUser, $appUser] = fix02d1Fixture();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 't', 'a' => 'x', 'd' => 'y'],
        'acl' => ['field_access' => ['hidden_fields' => [
            'app_users' => [(string) $appUser->id => ['a']],
            'dashboard_users' => [(string) $dashboardUser->id => ['d']],
        ]]],
    ]);

    // Identical numbers, and still no bleed between the two spaces.
    expect($record->getHiddenFieldsForPrincipal(fix02d1Principal($app, $appUser), $app))->toBe(['a'])
        ->and($record->getHiddenFieldsForUser($dashboardUser, $app))->toBe(['d']);
});

test('typed and legacy entries for the same principal are unioned', function (): void {
    [$app, $collection, $dashboardUser, $appUser] = fix02d1Fixture();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 't', 'a' => 'x', 'l' => 'y'],
        'acl' => ['field_access' => ['hidden_fields' => [
            'app_users' => [(string) $appUser->id => ['a']],
            'users' => [(string) $appUser->id => ['l']],
        ]]],
    ]);

    expect($record->getHiddenFieldsForPrincipal(fix02d1Principal($app, $appUser), $app))
        ->toEqualCanonicalizing(['a', 'l']);
});

test('role restrictions still apply alongside a legacy entry', function (): void {
    [$app, $collection, $dashboardUser, $appUser] = fix02d1Fixture();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 't', 'r' => 'x', 'l' => 'y'],
        'acl' => ['field_access' => ['hidden_fields' => [
            'roles' => ['member' => ['r']],
            'users' => [(string) $dashboardUser->id => ['l']],
        ]]],
    ]);

    expect($record->getHiddenFieldsForUser($dashboardUser, $app))->toEqualCanonicalizing(['r', 'l']);
});

test('malformed field_access entries are ignored rather than throwing', function (): void {
    [$app, $collection, $dashboardUser, $appUser] = fix02d1Fixture();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 't', 'salary' => 'VISIBLE'],
        'acl' => ['read' => ['public' => true], 'field_access' => [
            'hidden_fields' => [
                'users' => [(string) $appUser->id => 'salary'],
                'app_users' => [(string) $appUser->id => ['salary', 42, null]],
            ],
            'readonly_fields' => ['users' => [(string) $dashboardUser->id => 7]],
        ]],
    ]);

    // The scalar map drops out. Numeric members are cast, not discarded: a field can
    // legitimately be named by a number, and dropping it would expose it.
    expect($record->getHiddenFieldsForPrincipal(fix02d1Principal($app, $appUser), $app))
        ->toEqualCanonicalizing(['salary', '42'])
        ->and($record->getReadonlyFieldsForUser($dashboardUser, $app))->toBe([]);

    $base = "/api/apps/{$app->id}/collections/{$collection->id}/records";
    $this->getJson("{$base}/{$record->id}", fix02d1Session($app, $appUser))->assertOk();
    $this->actingAs($dashboardUser, 'sanctum')->getJson("{$base}/{$record->id}")->assertOk();
});

test('an empty or absent field_access leaves data intact', function (): void {
    [$app, $collection, $dashboardUser, $appUser] = fix02d1Fixture();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 't', 'salary' => 'VISIBLE'],
        'acl' => ['read' => ['public' => true]],
    ]);

    expect($record->getHiddenFieldsForPrincipal(fix02d1Principal($app, $appUser), $app))->toBe([])
        ->and($record->getHiddenFieldsForUser($dashboardUser, $app))->toBe([])
        ->and($record->getFilteredDataForUser($dashboardUser, $app))->toBe(['title' => 't', 'salary' => 'VISIBLE']);
});

test('a key principal still bypasses field_access', function (): void {
    [$app, $collection, , $appUser] = fix02d1Fixture();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 't', 'salary' => 'VISIBLE'],
        'acl' => ['field_access' => ['hidden_fields' => ['users' => [(string) $appUser->id => ['salary']]]]],
    ]);

    $master = new PrincipalDTO(type: 'key', appId: $app->id, isMasterKey: true);

    expect($record->getHiddenFieldsForPrincipal($master, $app))->toBe([]);
});

test('a legacy restriction grants nothing it did not already allow', function (): void {
    [$app, $collection, $dashboardUser, $appUser] = fix02d1Fixture();

    // field_access names the app user, but acl.read does not. Restriction is not grant.
    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'created_by' => null,
        'data' => ['title' => 'NOT-READABLE', 'salary' => 'x'],
        'acl' => [
            'read' => ['app_users' => [$appUser->id + 1000]],
            'field_access' => ['hidden_fields' => ['users' => [(string) $appUser->id => ['salary']]]],
        ],
    ]);

    expect($record->canPrincipalRead(fix02d1Principal($app, $appUser), $app))->toBeFalse()
        ->and($record->canUserRead($dashboardUser, $app))->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| A malformed field_access map must not 500 every read of the record
|--------------------------------------------------------------------------
*/

test('a scalar where a field_access map belongs yields no restrictions', function (): void {
    [$app, $collection, $dashboardUser, $appUser] = fix02d1Fixture();

    // `acl.field_access` is validated only as an array, so every level under it is
    // whatever was stored. A scalar here used to reach a typed parameter and 500.
    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 't', 'salary' => 'VISIBLE'],
        'acl' => ['read' => ['public' => true], 'field_access' => [
            'hidden_fields' => 'not-a-map',
            'readonly_fields' => 7,
        ]],
    ]);

    expect($record->getHiddenFieldsForPrincipal(fix02d1Principal($app, $appUser), $app))->toBe([])
        ->and($record->getHiddenFieldsForUser($dashboardUser, $app))->toBe([])
        ->and($record->getReadonlyFieldsForUser($dashboardUser, $app))->toBe([]);

    $base = "/api/apps/{$app->id}/collections/{$collection->id}/records";
    $this->getJson("{$base}/{$record->id}", fix02d1Session($app, $appUser))->assertOk();
    $this->actingAs($dashboardUser, 'sanctum')->getJson("{$base}/{$record->id}")->assertOk();
    $this->actingAs($dashboardUser, 'sanctum')->getJson($base)->assertOk();
});

test('a scalar role leaf yields no restrictions', function (): void {
    [$app, $collection, $dashboardUser] = fix02d1Fixture();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 't', 'salary' => 'VISIBLE'],
        'acl' => ['read' => ['public' => true], 'field_access' => [
            'hidden_fields' => ['roles' => ['member' => 'not-a-list']],
            'readonly_fields' => ['roles' => ['member' => 'not-a-list']],
        ]],
    ]);

    expect($record->getHiddenFieldsForUser($dashboardUser, $app))->toBe([])
        ->and($record->getReadonlyFieldsForUser($dashboardUser, $app))->toBe([]);

    $this->actingAs($dashboardUser, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records/{$record->id}")
        ->assertOk();
});

test('a numeric field name is still redacted rather than dropped', function (): void {
    [$app, $collection, , $appUser] = fix02d1Fixture();

    // JSON permits numbers in the list, and json_decode makes the data key an int too.
    // Filtering them out as "not a string" would expose exactly the field being hidden.
    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 't', '100' => 'NUMERIC-CANARY'],
        'acl' => ['read' => ['public' => true], 'field_access' => [
            'hidden_fields' => ['users' => [(string) $appUser->id => [100]]],
        ]],
    ]);

    expect($record->getHiddenFieldsForPrincipal(fix02d1Principal($app, $appUser), $app))->toBe(['100'])
        ->and($record->getFilteredDataForPrincipal(fix02d1Principal($app, $appUser), $app))
        ->not->toHaveKey('100');

    expect($this->getJson(
        "/api/apps/{$app->id}/collections/{$collection->id}/records/{$record->id}",
        fix02d1Session($app, $appUser),
    )->assertOk()->getContent())->not->toContain('NUMERIC-CANARY');
});

test('a hidden relation field is not resolved through include', function (): void {
    $app = App::factory()->create();
    $all = ['create' => true, 'read' => true, 'update' => true, 'delete' => true];

    $authors = Collection::factory()->create([
        'app_id' => $app->id, 'name' => 'authors', 'app_user_permissions' => $all,
        'schema' => ['fields' => [['name' => 'title', 'type' => 'string', 'required' => true]]],
    ]);
    $posts = Collection::factory()->create([
        'app_id' => $app->id, 'name' => 'posts', 'app_user_permissions' => $all,
        'schema' => ['fields' => [
            ['name' => 'title', 'type' => 'string', 'required' => true],
            ['name' => 'author', 'type' => 'relation', 'target_collection' => 'authors', 'mode' => 'one'],
        ]],
    ]);

    $user = AppUser::factory()->create(['app_id' => $app->id]);
    $headers = fix02d1Session($app, $user);

    $author = Record::factory()->create([
        'app_id' => $app->id, 'collection_id' => $authors->id,
        'data' => ['title' => 'HIDDEN-AUTHOR-BODY'],
        'acl' => ['read' => ['public' => true]],
    ]);

    // `author` is itself hidden, so neither the id nor the related body may come back.
    $post = Record::factory()->create([
        'app_id' => $app->id, 'collection_id' => $posts->id, 'created_by' => $user->id,
        'data' => ['title' => 'Post', 'author' => $author->id],
        'acl' => [
            'read' => ['app_users' => [$user->id]],
            'field_access' => ['hidden_fields' => ['users' => [(string) $user->id => ['author']]]],
        ],
    ]);

    $body = $this->getJson(
        "/api/apps/{$app->id}/collections/{$posts->id}/records/{$post->id}?include=author",
        $headers,
    )->assertOk()->getContent();

    expect($body)->toContain('Post')
        ->and($body)->not->toContain('HIDDEN-AUTHOR-BODY');
});
