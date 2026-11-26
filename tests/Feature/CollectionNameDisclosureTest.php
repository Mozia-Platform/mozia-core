<?php

use App\Enums\AppKeyType;
use App\Enums\Permission;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppRole;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;

/*
|--------------------------------------------------------------------------
| Collection writes authorize before they validate
|--------------------------------------------------------------------------
|
| POST/PUT /api/apps/{app}/collections run mozia.app-auth (authentication, app
| membership, a key's route capability), then the form request, then the
| controller's `update` gate. A caller who passed the middleware but not the gate
| -- an app user (anyone can sign up), a member without app.update -- reached the
| schema validator, which looks up a relation's target_collection in the app:
| "The target collection X does not exist in this app." (422) for a missing name,
| the controller's 403 for an existing one. That told them which server-only
| collections exist. The form requests now authorize with the same gate, so such a
| caller gets the same 403 whatever the name; authorized callers keep the 422s.
*/

const DISC_SECRET = 'entitlements';
const DISC_MISSING = 'no-such-collection';
const DISC_DUPLICATE_MESSAGE = 'A collection with this name already exists in this app.';

/**
 * An app with one existing (server-only) collection, a second collection to rename,
 * and an unrelated app whose principals must not learn anything about it either.
 *
 * @return array{app: App, owner: User, todos: Collection, other: App, otherOwner: User}
 */
function discFixture(): array
{
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);

    Collection::factory()->create(['app_id' => $app->id, 'name' => DISC_SECRET]);
    $todos = Collection::factory()->create(['app_id' => $app->id, 'name' => 'todos']);

    $otherOwner = User::factory()->create();
    $other = App::factory()->create(['owner_id' => $otherOwner->id]);
    $other->users()->attach($otherOwner->id, ['role' => 'admin']);

    return ['app' => $app, 'owner' => $owner, 'todos' => $todos, 'other' => $other, 'otherOwner' => $otherOwner];
}

/**
 * @param  array<Permission>  $permissions
 */
function discMember(App $app, string $slug, array $permissions): User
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

function discKeyHeaders(App $app, AppKeyType $type): array
{
    $key = AppKey::factory()->ofType($type)->create(['app_id' => $app->id]);
    $raw = property_exists($key, 'rawKey') && is_string($key->rawKey) ? $key->rawKey : (string) $key->key_value;

    return ['X-Mozia-App-Key' => $raw];
}

function discSessionHeaders(App $app): array
{
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);
    $raw = 'mz_session_'.bin2hex(random_bytes(16));
    AppSession::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
        'token_hash' => AppSession::hashToken($raw),
        'expires_at' => now()->addDay(),
    ]);

    return ['X-Mozia-Session-Token' => $raw];
}

/**
 * Sets the test up to send every following request as $who and returns a sender.
 *
 * @param  array{app: App, owner: User, todos: Collection, other: App, otherOwner: User}  $f
 * @return Closure(string, string, array): TestResponse
 */
function discAs(string $who, array $f): Closure
{
    $app = $f['app'];

    $user = match ($who) {
        'owner' => $f['owner'],
        'manager' => discMember($app, 'manager', [Permission::AppUpdate, Permission::CollectionsRead]),
        'editor' => discMember($app, 'collection-editor', [
            Permission::CollectionsCreate, Permission::CollectionsRead, Permission::CollectionsUpdate,
        ]),
        'viewer' => discMember($app, 'reader', [Permission::CollectionsRead, Permission::RecordsRead]),
        'other app member' => $f['otherOwner'],
        default => null,
    };

    $headers = match ($who) {
        'server key' => discKeyHeaders($app, AppKeyType::RestApiKey),
        'app user' => discSessionHeaders($app),
        'public key' => discKeyHeaders($app, AppKeyType::ClientKey),
        'file key' => discKeyHeaders($app, AppKeyType::FileKey),
        'other app key' => discKeyHeaders($f['other'], AppKeyType::RestApiKey),
        default => [],
    };

    return function (string $method, string $uri, array $data) use ($user, $headers): TestResponse {
        $test = $user !== null ? test()->actingAs($user, 'sanctum') : test();

        return $test->withHeaders($headers)->json($method, $uri, $data);
    };
}

function discRelationSchema(string $target): array
{
    return ['fields' => [['name' => 'link', 'type' => 'relation', 'target_collection' => $target, 'mode' => 'one']]];
}

/**
 * The six probes, each sent once with an existing and once with a missing name.
 *
 * @return array<string, array{0: string, 1: string, 2: Closure(string): array}>
 */
function discProbes(array $f): array
{
    $app = $f['app'];
    $todos = $f['todos'];
    $create = "/api/apps/{$app->id}/collections";
    $update = "/api/apps/{$app->id}/collections/{$todos->id}";

    return [
        'create with that name' => ['POST', $create, fn (string $name): array => ['name' => $name]],
        'create with a relation to it' => ['POST', $create, fn (string $name): array => [
            'name' => 'fresh_'.bin2hex(random_bytes(3)),
            'schema' => discRelationSchema($name),
        ]],
        'rename onto it' => ['PUT', $update, fn (string $name): array => ['name' => $name]],
        'update with a relation to it' => ['PUT', $update, fn (string $name): array => [
            'schema' => discRelationSchema($name),
        ]],
    ];
}

dataset('unauthorized callers', [
    'a member with collections.create/update but not app.update' => ['editor', 403],
    'a member with read-only access' => ['viewer', 403],
    'an app user with a session' => ['app user', 403],
    'a public client key' => ['public key', 403],
    'a server key without collection capabilities' => ['file key', 403],
    'a member of another app' => ['other app member', 403],
    'a server key of another app' => ['other app key', 403],
]);

test('an unauthorized caller gets the same answer for an existing and a missing name', function (string $who, int $status) {
    $f = discFixture();
    $send = discAs($who, $f);

    foreach (discProbes($f) as $probe => [$method, $uri, $payload]) {
        $existing = $send($method, $uri, $payload(DISC_SECRET));
        $missing = $send($method, $uri, $payload(DISC_MISSING));

        expect($existing->status())->toBe($status, "{$probe}: existing name")
            ->and($missing->status())->toBe($status, "{$probe}: missing name")
            ->and($existing->json())->toBe($missing->json(), "{$probe}: bodies differ")
            ->and($existing->json('code'))->toBe('FORBIDDEN', $probe);
    }

    // Nothing was written.
    expect(Collection::query()->where('app_id', $f['app']->id)->pluck('name')->sort()->values()->all())
        ->toBe([DISC_SECRET, 'todos']);
})->with('unauthorized callers');

test('an unauthenticated caller gets 401 whatever the name', function () {
    $f = discFixture();

    foreach (discProbes($f) as $probe => [$method, $uri, $payload]) {
        $existing = $this->json($method, $uri, $payload(DISC_SECRET));
        $missing = $this->json($method, $uri, $payload(DISC_MISSING));

        expect($existing->status())->toBe(401, $probe)
            ->and($existing->json())->toBe($missing->json(), $probe);
    }
});

test('an unauthorized caller is refused before an invalid payload is examined', function () {
    $f = discFixture();
    $send = discAs('app user', $f);

    // A payload that fails plain validation got 422 before; validation is for
    // callers who may write.
    $send('POST', "/api/apps/{$f['app']->id}/collections", ['name' => ''])->assertForbidden();
    $send('PUT', "/api/apps/{$f['app']->id}/collections/{$f['todos']->id}", ['schema' => 'nope'])->assertForbidden();
});

dataset('authorized callers', ['owner', 'manager', 'server key']);

test('an authorized caller still gets the 422s and the successes', function (string $who) {
    $f = discFixture();
    $send = discAs($who, $f);
    $app = $f['app'];
    $create = "/api/apps/{$app->id}/collections";
    $update = "/api/apps/{$app->id}/collections/{$f['todos']->id}";

    // Duplicate name on create.
    $send('POST', $create, ['name' => DISC_SECRET])
        ->assertUnprocessable()
        ->assertJsonPath('errors.name.0', DISC_DUPLICATE_MESSAGE);
    $send('POST', $create, ['name' => 'brand_new'])->assertCreated();

    // Relation target on create.
    $send('POST', $create, ['name' => 'with_missing_target', 'schema' => discRelationSchema(DISC_MISSING)])
        ->assertUnprocessable()
        ->assertJsonPath(
            'errors',
            ['schema.fields.0.target_collection' => ['The target collection '.DISC_MISSING.' does not exist in this app.']],
        );
    $send('POST', $create, ['name' => 'with_target', 'schema' => discRelationSchema(DISC_SECRET)])
        ->assertCreated();

    // Relation target on update.
    $send('PUT', $update, ['schema' => discRelationSchema(DISC_MISSING)])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['schema.fields.0.target_collection'], 'errors');
    $send('PUT', $update, ['schema' => discRelationSchema(DISC_SECRET)])->assertOk();

    // Rename onto an existing name, then onto a free one.
    $send('PUT', $update, ['name' => DISC_SECRET])
        ->assertUnprocessable()
        ->assertJsonPath('errors.name.0', DISC_DUPLICATE_MESSAGE);
    $send('PUT', $update, ['name' => 'renamed'])->assertOk()->assertJsonPath('data.name', 'renamed');

    // Plain validation still answers 422 for them.
    $send('POST', $create, ['name' => ''])->assertUnprocessable();
})->with('authorized callers');
