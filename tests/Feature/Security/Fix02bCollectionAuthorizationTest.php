<?php

use App\Enums\AppKeyType;
use App\Jobs\BroadcastRealtimeEventJob;
use App\Models\User;
use App\Realtime\RealtimeCredentialReference;
use App\Realtime\RealtimeRecordEvent;
use App\Realtime\RealtimeSubscription;
use App\Realtime\RealtimeSubscriptionManager;
use App\Support\Query\QueryDTO;
use Illuminate\Support\Facades\Event;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

beforeEach(function (): void {
    // PROD-01: these assert on subscription authorization, which needs a deployment
    // that can serve realtime at all.
    enableRealtimeTransport();
});

/**
 * FIX-02B — collection-level authorization.
 *
 * A collection is server-only until its owner says otherwise. These tests are about the
 * gate in front of the record ACL: who may reach a collection's records at all. The ACL
 * behaviour behind the gate is covered by Fix02SdkWriteAuthTest.
 */
function fix02bSession(App $app, AppUser $appUser): array
{
    $rawToken = 'mz_session_'.bin2hex(random_bytes(32));

    AppSession::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
        'token_hash' => AppSession::hashToken($rawToken),
        'expires_at' => now()->addDay(),
    ]);

    return ['X-Mozia-Session-Token' => $rawToken];
}

/** @param array<string, bool>|null $permissions */
function fix02bCollection(App $app, ?array $permissions, string $name = 'items'): Collection
{
    return Collection::factory()->create([
        'app_id' => $app->id,
        'name' => $name,
        'app_user_permissions' => $permissions,
    ]);
}

function fix02bAll(): array
{
    return ['create' => true, 'read' => true, 'update' => true, 'delete' => true];
}

function fix02bUrl(App $app, Collection $collection, ?Record $record = null): string
{
    $base = "/api/apps/{$app->id}/collections/{$collection->id}/records";

    return $record ? "{$base}/{$record->id}" : $base;
}

/*
|--------------------------------------------------------------------------
| Server-only collections are invisible to app users
|--------------------------------------------------------------------------
*/

test('a collection with no app-user permissions is server-only for every record action', function (): void {
    $app = App::factory()->create();
    $collection = fix02bCollection($app, null, 'prices');
    $user = AppUser::factory()->create(['app_id' => $app->id]);
    $headers = fix02bSession($app, $user);

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'one'],
    ]);

    // 404 everywhere: a 403 would confirm the collection exists.
    $this->getJson(fix02bUrl($app, $collection), $headers)->assertNotFound();
    $this->getJson(fix02bUrl($app, $collection, $record), $headers)->assertNotFound();
    $this->postJson(fix02bUrl($app, $collection), ['data' => ['title' => 'two']], $headers)->assertNotFound();
    $this->putJson(fix02bUrl($app, $collection, $record), ['data' => ['title' => 'three']], $headers)->assertNotFound();
    $this->patchJson(fix02bUrl($app, $collection, $record), ['data' => ['title' => 'four']], $headers)->assertNotFound();
    $this->deleteJson(fix02bUrl($app, $collection, $record), [], $headers)->assertNotFound();

    expect(Record::query()->count())->toBe(1)
        ->and($record->fresh()->data['title'])->toBe('one');
});

test('a legacy collection is not auto-granted when the column is absent', function (): void {
    $app = App::factory()->create();
    $collection = fix02bCollection($app, null, 'legacy');
    $user = AppUser::factory()->create(['app_id' => $app->id]);

    expect($collection->app_user_permissions)->toBeNull()
        ->and($collection->appUserCan('read'))->toBeFalse()
        ->and($collection->appUserCan('create'))->toBeFalse();

    $this->postJson(fix02bUrl($app, $collection), ['data' => ['title' => 'one']], fix02bSession($app, $user))
        ->assertNotFound();
});

test('an empty permissions object grants nothing', function (): void {
    $app = App::factory()->create();
    $collection = fix02bCollection($app, [], 'empty');
    $user = AppUser::factory()->create(['app_id' => $app->id]);

    $this->postJson(fix02bUrl($app, $collection), ['data' => ['title' => 'one']], fix02bSession($app, $user))
        ->assertNotFound();
});

dataset('truthy non-booleans', [
    'string true' => 'true',
    'integer one' => 1,
    'string one' => '1',
    'string yes' => 'yes',
]);

test('only boolean true grants a permission', function (mixed $value): void {
    $app = App::factory()->create();
    $collection = fix02bCollection($app, ['create' => $value, 'read' => $value], 'coerced');
    $user = AppUser::factory()->create(['app_id' => $app->id]);

    $this->postJson(fix02bUrl($app, $collection), ['data' => ['title' => 'one']], fix02bSession($app, $user))
        ->assertNotFound();

    expect(Record::query()->count())->toBe(0);
})->with('truthy non-booleans');

/*
|--------------------------------------------------------------------------
| Each action is granted independently
|--------------------------------------------------------------------------
*/

test('read access does not imply create access', function (): void {
    $app = App::factory()->create();
    $collection = fix02bCollection($app, ['read' => true], 'readonly');
    $user = AppUser::factory()->create(['app_id' => $app->id]);
    $headers = fix02bSession($app, $user);

    $this->getJson(fix02bUrl($app, $collection), $headers)->assertOk();

    $this->postJson(fix02bUrl($app, $collection), ['data' => ['title' => 'one']], $headers)->assertNotFound();

    expect(Record::query()->count())->toBe(0);
});

test('create access does not imply update or delete access', function (): void {
    $app = App::factory()->create();
    $collection = fix02bCollection($app, ['create' => true, 'read' => true], 'append-only');
    $user = AppUser::factory()->create(['app_id' => $app->id]);
    $headers = fix02bSession($app, $user);

    $id = $this->postJson(fix02bUrl($app, $collection), ['data' => ['title' => 'one']], $headers)
        ->assertCreated()->json('data.id');
    $record = Record::query()->findOrFail($id);

    $this->putJson(fix02bUrl($app, $collection, $record), ['data' => ['title' => 'two']], $headers)->assertNotFound();
    $this->deleteJson(fix02bUrl($app, $collection, $record), [], $headers)->assertNotFound();

    expect($record->fresh()->data['title'])->toBe('one');
});

test('update access does not imply delete access even for the record owner', function (): void {
    $app = App::factory()->create();
    $collection = fix02bCollection($app, ['create' => true, 'read' => true, 'update' => true], 'no-delete');
    $user = AppUser::factory()->create(['app_id' => $app->id]);
    $headers = fix02bSession($app, $user);

    $id = $this->postJson(fix02bUrl($app, $collection), ['data' => ['title' => 'one']], $headers)
        ->assertCreated()->json('data.id');
    $record = Record::query()->findOrFail($id);

    $this->putJson(fix02bUrl($app, $collection, $record), ['data' => ['title' => 'two']], $headers)->assertOk();
    $this->deleteJson(fix02bUrl($app, $collection, $record), [], $headers)->assertNotFound();

    expect(Record::query()->whereKey($record->id)->exists())->toBeTrue();
});

/*
|--------------------------------------------------------------------------
| The collection gate runs before the record ACL and the field ACL
|--------------------------------------------------------------------------
*/

test('a record ACL naming the app user does not open a server-only collection', function (): void {
    $app = App::factory()->create();
    $collection = fix02bCollection($app, null, 'audit-log');
    $user = AppUser::factory()->create(['app_id' => $app->id]);

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'created_by' => $user->id,
        'data' => ['title' => 'secret'],
        'acl' => [
            'read' => ['public' => true, 'app_users' => [$user->id]],
            'write' => ['app_users' => [$user->id]],
        ],
    ]);

    $headers = fix02bSession($app, $user);

    $this->getJson(fix02bUrl($app, $collection, $record), $headers)->assertNotFound();
    $this->putJson(fix02bUrl($app, $collection, $record), ['data' => ['title' => 'tampered']], $headers)
        ->assertNotFound();

    expect($record->fresh()->data['title'])->toBe('secret');
});

test('owning a record does not open a server-only collection', function (): void {
    $app = App::factory()->create();
    $open = fix02bCollection($app, fix02bAll(), 'notes');
    $user = AppUser::factory()->create(['app_id' => $app->id]);
    $headers = fix02bSession($app, $user);

    $id = $this->postJson(fix02bUrl($app, $open), ['data' => ['title' => 'mine']], $headers)
        ->assertCreated()->json('data.id');
    $record = Record::query()->findOrFail($id);

    // Same owner, same app -- the collection is then closed underneath them.
    $open->update(['app_user_permissions' => null]);

    $this->getJson(fix02bUrl($app, $open, $record), $headers)->assertNotFound();
    $this->deleteJson(fix02bUrl($app, $open, $record), [], $headers)->assertNotFound();

    expect(Record::query()->whereKey($record->id)->exists())->toBeTrue();
});

test('the collection gate applies to an ACL rewrite by the record owner', function (): void {
    $app = App::factory()->create();
    $collection = fix02bCollection($app, ['create' => true, 'read' => true], 'append-only');
    $user = AppUser::factory()->create(['app_id' => $app->id]);
    $headers = fix02bSession($app, $user);

    $id = $this->postJson(fix02bUrl($app, $collection), ['data' => ['title' => 'one']], $headers)
        ->assertCreated()->json('data.id');
    $record = Record::query()->findOrFail($id);

    $this->putJson(fix02bUrl($app, $collection, $record), [
        'acl' => ['read' => ['public' => true]],
    ], $headers)->assertNotFound();

    expect($record->fresh()->acl['read']['app_users'])->toBe([$user->id]);
});

/*
|--------------------------------------------------------------------------
| Cross-tenant isolation
|--------------------------------------------------------------------------
*/

test('an open collection in one app is not reachable with another apps session', function (): void {
    $appA = App::factory()->create();
    $appB = App::factory()->create();
    $collectionB = fix02bCollection($appB, fix02bAll(), 'shared-name');
    $userA = AppUser::factory()->create(['app_id' => $appA->id]);

    $this->postJson(fix02bUrl($appB, $collectionB), ['data' => ['title' => 'one']], fix02bSession($appA, $userA))
        ->assertUnauthorized();

    expect(Record::query()->count())->toBe(0);
});

test('a collection id from another app cannot be smuggled into this apps route', function (): void {
    $appA = App::factory()->create();
    $appB = App::factory()->create();
    $collectionB = fix02bCollection($appB, fix02bAll(), 'other-app');
    $userA = AppUser::factory()->create(['app_id' => $appA->id]);
    fix02bCollection($appA, fix02bAll(), 'mine');

    $this->postJson(
        "/api/apps/{$appA->id}/collections/{$collectionB->id}/records",
        ['data' => ['title' => 'one']],
        fix02bSession($appA, $userA),
    )->assertNotFound();

    expect(Record::query()->count())->toBe(0);
});

test('a revoked session loses access to an open collection', function (): void {
    $app = App::factory()->create();
    $collection = fix02bCollection($app, fix02bAll(), 'notes');
    $user = AppUser::factory()->create(['app_id' => $app->id]);
    $headers = fix02bSession($app, $user);

    $this->postJson(fix02bUrl($app, $collection), ['data' => ['title' => 'one']], $headers)->assertCreated();

    AppSession::query()->where('app_user_id', $user->id)->delete();

    $this->postJson(fix02bUrl($app, $collection), ['data' => ['title' => 'two']], $headers)->assertUnauthorized();

    expect(Record::query()->count())->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Server-side and dashboard semantics are unchanged
|--------------------------------------------------------------------------
*/

test('a secret key still writes a server-only collection', function (): void {
    $app = App::factory()->create();
    $collection = fix02bCollection($app, null, 'prices');
    $key = AppKey::factory()->ofType(AppKeyType::RestApiKey)->create(['app_id' => $app->id]);

    $this->postJson(fix02bUrl($app, $collection), ['data' => ['title' => 'one']], [
        'X-Mozia-App-Key' => $key->rawKey,
    ])->assertCreated();

    expect(Record::query()->count())->toBe(1);
});

test('a master key still reads a server-only collection', function (): void {
    $app = App::factory()->create();
    $collection = fix02bCollection($app, null, 'prices');
    $record = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $collection->id]);
    $master = AppKey::factory()->ofType(AppKeyType::MasterKey)->create(['app_id' => $app->id]);

    $this->getJson(fix02bUrl($app, $collection, $record), ['X-Mozia-App-Key' => $master->rawKey])
        ->assertOk();
});

test('an open collection still does not let a public app key write', function (AppKeyType $type): void {
    $app = App::factory()->create();
    $collection = fix02bCollection($app, fix02bAll(), 'notes');
    $key = AppKey::factory()->ofType($type)->create(['app_id' => $app->id]);

    // Opting a collection in to app users must never widen what a public key may do.
    $this->postJson(fix02bUrl($app, $collection), ['data' => ['title' => 'one']], [
        'X-Mozia-App-Key' => $key->rawKey,
    ])->assertForbidden();

    expect(Record::query()->count())->toBe(0);
})->with([
    'javascript key' => AppKeyType::JavascriptKey,
    'client key' => AppKeyType::ClientKey,
    'dotnet key' => AppKeyType::DotnetKey,
]);

/*
|--------------------------------------------------------------------------
| Permissions are management-only data
|--------------------------------------------------------------------------
*/

test('a secret key can grant and revoke app-user permissions on a collection', function (): void {
    $app = App::factory()->create();
    $collection = fix02bCollection($app, null, 'notes');
    $user = AppUser::factory()->create(['app_id' => $app->id]);
    $session = fix02bSession($app, $user);
    $key = AppKey::factory()->ofType(AppKeyType::MasterKey)->create(['app_id' => $app->id]);
    $keyHeader = ['X-Mozia-App-Key' => $key->rawKey];

    $this->postJson(fix02bUrl($app, $collection), ['data' => ['title' => 'one']], $session)->assertNotFound();

    $this->putJson("/api/apps/{$app->id}/collections/{$collection->id}", [
        'app_user_permissions' => ['create' => true, 'read' => true],
    ], $keyHeader)->assertOk()
        ->assertJsonPath('data.app_user_permissions.create', true);

    $this->postJson(fix02bUrl($app, $collection), ['data' => ['title' => 'one']], $session)->assertCreated();

    $this->putJson("/api/apps/{$app->id}/collections/{$collection->id}", [
        'app_user_permissions' => null,
    ], $keyHeader)->assertOk();

    $this->postJson(fix02bUrl($app, $collection), ['data' => ['title' => 'two']], $session)->assertNotFound();

    expect(Record::query()->count())->toBe(1);
});

test('a collection created without permissions is server-only', function (): void {
    $app = App::factory()->create();
    $key = AppKey::factory()->ofType(AppKeyType::MasterKey)->create(['app_id' => $app->id]);
    $user = AppUser::factory()->create(['app_id' => $app->id]);

    $id = $this->postJson("/api/apps/{$app->id}/collections", ['name' => 'fresh'], [
        'X-Mozia-App-Key' => $key->rawKey,
    ])->assertCreated()->json('data.id');

    $collection = Collection::query()->findOrFail($id);

    expect($collection->app_user_permissions)->toBeNull();

    $this->postJson(fix02bUrl($app, $collection), ['data' => ['title' => 'one']], fix02bSession($app, $user))
        ->assertNotFound();
});

test('an app user cannot grant themselves collection permissions', function (): void {
    $app = App::factory()->create();
    $collection = fix02bCollection($app, null, 'prices');
    $user = AppUser::factory()->create(['app_id' => $app->id]);
    $headers = fix02bSession($app, $user);

    // The collection management routes are closed to app-user principals outright.
    $this->putJson("/api/apps/{$app->id}/collections/{$collection->id}", [
        'app_user_permissions' => fix02bAll(),
    ], $headers)->assertForbidden();

    $this->postJson("/api/apps/{$app->id}/collections", [
        'name' => 'mine',
        'app_user_permissions' => fix02bAll(),
    ], $headers)->assertForbidden();

    expect($collection->fresh()->app_user_permissions)->toBeNull();
});

test('a public app key cannot grant collection permissions', function (): void {
    $app = App::factory()->create();
    $collection = fix02bCollection($app, null, 'prices');
    $key = AppKey::factory()->ofType(AppKeyType::JavascriptKey)->create(['app_id' => $app->id]);

    $this->putJson("/api/apps/{$app->id}/collections/{$collection->id}", [
        'app_user_permissions' => fix02bAll(),
    ], ['X-Mozia-App-Key' => $key->rawKey])->assertForbidden();

    expect($collection->fresh()->app_user_permissions)->toBeNull();
});

/*
|--------------------------------------------------------------------------
| Search spans every collection, so it has to honour both gates
|--------------------------------------------------------------------------
*/

test('search does not return records from a server-only collection to an app user', function (): void {
    $app = App::factory()->create();
    $serverOnly = fix02bCollection($app, null, 'prices');
    $open = fix02bCollection($app, fix02bAll(), 'notes');
    $user = AppUser::factory()->create(['app_id' => $app->id]);
    $headers = fix02bSession($app, $user);

    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $serverOnly->id,
        'data' => ['title' => 'NEEDLE wholesale cost'],
    ]);
    $this->postJson(fix02bUrl($app, $open), ['data' => ['title' => 'NEEDLE public note']], $headers)
        ->assertCreated();

    $response = $this->getJson("/api/apps/{$app->id}/search?q=NEEDLE", $headers)->assertOk();

    expect($response->json('data'))->toHaveCount(1)
        ->and($response->json('data.0.data.title'))->toBe('NEEDLE public note');
});

test('search applies the record ACL, not just the collection gate', function (): void {
    $app = App::factory()->create();
    $open = fix02bCollection($app, fix02bAll(), 'notes');
    $owner = AppUser::factory()->create(['app_id' => $app->id]);
    $stranger = AppUser::factory()->create(['app_id' => $app->id]);

    $this->postJson(fix02bUrl($app, $open), ['data' => ['title' => 'NEEDLE private']], fix02bSession($app, $owner))
        ->assertCreated();

    $response = $this->getJson("/api/apps/{$app->id}/search?q=NEEDLE", fix02bSession($app, $stranger))
        ->assertOk();

    // The total counts what this caller may see, not what matched: reporting the raw
    // SQL count would be a count of records the ACL hides from them.
    expect($response->json('data'))->toBeEmpty()
        ->and($response->json('meta.total'))->toBe(0);
});

test('search does not let an app user target a server-only collection by id', function (): void {
    $app = App::factory()->create();
    $serverOnly = fix02bCollection($app, null, 'prices');
    fix02bCollection($app, fix02bAll(), 'notes');
    $user = AppUser::factory()->create(['app_id' => $app->id]);

    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $serverOnly->id,
        'data' => ['title' => 'NEEDLE cost'],
    ]);

    $response = $this->getJson(
        "/api/apps/{$app->id}/search?q=NEEDLE&collection_id={$serverOnly->id}",
        fix02bSession($app, $user),
    )->assertOk();

    expect($response->json('data'))->toBeEmpty();
});

test('search returns nothing to an app user when no collection is open', function (): void {
    $app = App::factory()->create();
    $serverOnly = fix02bCollection($app, null, 'prices');
    $user = AppUser::factory()->create(['app_id' => $app->id]);

    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $serverOnly->id,
        'data' => ['title' => 'NEEDLE cost'],
    ]);

    $response = $this->getJson("/api/apps/{$app->id}/search?q=NEEDLE", fix02bSession($app, $user))
        ->assertOk();

    expect($response->json('data'))->toBeEmpty()
        ->and($response->json('meta.total'))->toBe(0);
});

test('search no longer hands a public app key records the record ACL hides', function (): void {
    $app = App::factory()->create();
    $collection = fix02bCollection($app, fix02bAll(), 'notes');
    $key = AppKey::factory()->ofType(AppKeyType::JavascriptKey)->create(['app_id' => $app->id]);

    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'NEEDLE restricted'],
        'acl' => ['read' => ['app_users' => [4242]]],
    ]);

    $response = $this->getJson("/api/apps/{$app->id}/search?q=NEEDLE", [
        'X-Mozia-App-Key' => $key->rawKey,
    ])->assertOk();

    expect($response->json('data'))->toBeEmpty();
});

test('a server-side key still searches every collection', function (): void {
    $app = App::factory()->create();
    $serverOnly = fix02bCollection($app, null, 'prices');
    $master = AppKey::factory()->ofType(AppKeyType::MasterKey)->create(['app_id' => $app->id]);

    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $serverOnly->id,
        'data' => ['title' => 'NEEDLE cost'],
        'acl' => ['read' => ['app_users' => [4242]]],
    ]);

    $response = $this->getJson("/api/apps/{$app->id}/search?q=NEEDLE", [
        'X-Mozia-App-Key' => $master->rawKey,
    ])->assertOk();

    expect($response->json('data'))->toHaveCount(1);
});

/*
|--------------------------------------------------------------------------
| Relation includes must not reach around the gate
|--------------------------------------------------------------------------
*/

test('a relation include cannot pull records out of a server-only collection', function (): void {
    $app = App::factory()->create();

    $serverOnly = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'prices',
        'app_user_permissions' => null,
        'schema' => ['fields' => [['name' => 'title', 'type' => 'string', 'required' => true]]],
    ]);

    $open = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'products',
        'app_user_permissions' => fix02bAll(),
        'schema' => ['fields' => [
            ['name' => 'title', 'type' => 'string', 'required' => true],
            ['name' => 'price', 'type' => 'relation', 'target_collection' => 'prices', 'mode' => 'one'],
        ]],
    ]);

    $user = AppUser::factory()->create(['app_id' => $app->id]);
    $headers = fix02bSession($app, $user);

    $priceRecord = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $serverOnly->id,
        'data' => ['title' => 'WHOLESALE-SECRET'],
        'acl' => null,
    ]);

    $product = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $open->id,
        'created_by' => $user->id,
        'data' => ['title' => 'Widget', 'price' => $priceRecord->id],
        'acl' => ['read' => ['app_users' => [$user->id]], 'write' => ['app_users' => [$user->id]]],
    ]);

    $body = $this->getJson(fix02bUrl($app, $open, $product).'?include=price', $headers)
        ->assertOk()
        ->getContent();

    expect($body)->not->toContain('WHOLESALE-SECRET');
});

test('a relation include still resolves between two open collections', function (): void {
    $app = App::factory()->create();

    $authors = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'authors',
        'app_user_permissions' => fix02bAll(),
        'schema' => ['fields' => [['name' => 'title', 'type' => 'string', 'required' => true]]],
    ]);

    $posts = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'posts',
        'app_user_permissions' => fix02bAll(),
        'schema' => ['fields' => [
            ['name' => 'title', 'type' => 'string', 'required' => true],
            ['name' => 'author', 'type' => 'relation', 'target_collection' => 'authors', 'mode' => 'one'],
        ]],
    ]);

    $user = AppUser::factory()->create(['app_id' => $app->id]);
    $headers = fix02bSession($app, $user);

    $author = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $authors->id,
        'data' => ['title' => 'VISIBLE-AUTHOR'],
        'acl' => null,
    ]);

    $post = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $posts->id,
        'created_by' => $user->id,
        'data' => ['title' => 'Post', 'author' => $author->id],
        'acl' => ['read' => ['app_users' => [$user->id]], 'write' => ['app_users' => [$user->id]]],
    ]);

    $body = $this->getJson(fix02bUrl($app, $posts, $post).'?include=author', $headers)
        ->assertOk()
        ->getContent();

    expect($body)->toContain('VISIBLE-AUTHOR');
});

/*
|--------------------------------------------------------------------------
| Realtime is subscribed by collection NAME, so it needs the gate too
|--------------------------------------------------------------------------
*/

test('an app user cannot subscribe to a server-only collection', function (): void {
    $app = App::factory()->create();
    fix02bCollection($app, null, 'entitlements');
    $user = AppUser::factory()->create(['app_id' => $app->id]);

    // 404 with the same wording as a collection that does not exist: subscribing by
    // name must not reveal that a server-only collection is there.
    $this->postJson("/api/apps/{$app->id}/realtime/subscribe", [
        'collection' => 'entitlements',
    ], fix02bSession($app, $user))->assertNotFound();

    $this->postJson("/api/apps/{$app->id}/realtime/subscribe", [
        'collection' => 'no-such-collection',
    ], fix02bSession($app, $user))->assertNotFound();
});

test('an app user can subscribe to a collection opened for reading', function (): void {
    $app = App::factory()->create();
    fix02bCollection($app, ['read' => true], 'notes');
    $user = AppUser::factory()->create(['app_id' => $app->id]);

    $this->postJson("/api/apps/{$app->id}/realtime/subscribe", [
        'collection' => 'notes',
    ], fix02bSession($app, $user))->assertCreated();
});

test('a collection open only for writing is not subscribable', function (): void {
    $app = App::factory()->create();
    fix02bCollection($app, ['create' => true], 'submissions');
    $user = AppUser::factory()->create(['app_id' => $app->id]);

    $this->postJson("/api/apps/{$app->id}/realtime/subscribe", [
        'collection' => 'submissions',
    ], fix02bSession($app, $user))->assertNotFound();
});

test('a secret key can still subscribe to a server-only collection', function (): void {
    $app = App::factory()->create();
    fix02bCollection($app, null, 'entitlements');
    $key = AppKey::factory()->ofType(AppKeyType::RestApiKey)->create(['app_id' => $app->id]);

    $this->postJson("/api/apps/{$app->id}/realtime/subscribe", [
        'collection' => 'entitlements',
    ], ['X-Mozia-App-Key' => $key->rawKey])->assertCreated();
});

test('closing a collection stops delivery to a subscription that was already open', function (): void {
    Event::fake([RealtimeRecordEvent::class]);

    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);

    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'notes',
        'schema' => null,
        'app_user_permissions' => ['read' => true],
    ]);

    $appUser = AppUser::factory()->create(['app_id' => $app->id]);
    $session = AppSession::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
        'token_hash' => AppSession::hashToken('fix02b-live-token'),
        'expires_at' => now()->addHour(),
    ]);

    $subscription = new RealtimeSubscription(
        id: 'fix02b-sub',
        appId: $app->id,
        collectionId: $collection->id,
        connectionId: 'fix02b-conn',
        channelToken: 'fix02b-channel',
        queryDto: new QueryDTO(conditions: []),
        credential: new RealtimeCredentialReference(RealtimeCredentialReference::APP_SESSION, $session->id),
        createdAt: now()->toISOString(),
    );
    app(RealtimeSubscriptionManager::class)->subscribe($subscription);

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'first'],
        'acl' => null,
    ]);

    $emit = function () use ($app, $collection, $record): void {
        app()->call([
            new BroadcastRealtimeEventJob($app->id, $collection->id, 'record.created', [
                'id' => $record->id,
                'collection_id' => $collection->id,
                'data' => $record->data ?? [],
                'acl' => $record->acl,
                'created_at' => $record->created_at?->toISOString(),
                'updated_at' => now()->addSecond()->toISOString(),
            ], null),
            'handle',
        ]);
    };

    $emit();
    expect(Event::dispatched(RealtimeRecordEvent::class))->toHaveCount(1);

    // The collection is closed underneath a subscription that is already open.
    $collection->update(['app_user_permissions' => null]);

    $emit();
    expect(Event::dispatched(RealtimeRecordEvent::class))->toHaveCount(1);
});

/*
|--------------------------------------------------------------------------
| The permission map is management detail, not client data
|--------------------------------------------------------------------------
*/

test('a public app key cannot read back which collections are open', function (AppKeyType $type): void {
    $app = App::factory()->create();
    fix02bCollection($app, null, 'entitlements');
    fix02bCollection($app, ['read' => true], 'notes');
    $key = AppKey::factory()->ofType($type)->create(['app_id' => $app->id]);

    // Public keys hold collections.read, so they reach this route. The permission map
    // would tell an attacker which collections are server-only and what the open ones
    // allow -- a target list read straight out of the shipped bundle.
    $response = $this->getJson("/api/apps/{$app->id}/collections", [
        'X-Mozia-App-Key' => $key->rawKey,
    ])->assertOk();

    foreach ($response->json('data') as $index => $collection) {
        expect($collection)->not->toHaveKey('app_user_permissions');
        $response->assertJsonMissingPath("data.{$index}.app_user_permissions");
    }
})->with([
    'javascript key' => AppKeyType::JavascriptKey,
    'client key' => AppKeyType::ClientKey,
    'dotnet key' => AppKeyType::DotnetKey,
]);

test('a key that may manage collections still sees the permission map', function (): void {
    $app = App::factory()->create();
    fix02bCollection($app, ['read' => true], 'notes');
    $key = AppKey::factory()->ofType(AppKeyType::MasterKey)->create(['app_id' => $app->id]);

    $this->getJson("/api/apps/{$app->id}/collections", ['X-Mozia-App-Key' => $key->rawKey])
        ->assertOk()
        ->assertJsonPath('data.0.app_user_permissions.read', true);
});

/*
|--------------------------------------------------------------------------
| Search must not report counts the ACL hid
|--------------------------------------------------------------------------
*/

test('search reports the same total on a page past the end as on the first page', function (): void {
    $app = App::factory()->create();
    $collection = fix02bCollection($app, ['read' => true], 'notes');
    $user = AppUser::factory()->create(['app_id' => $app->id]);
    $stranger = AppUser::factory()->create(['app_id' => $app->id]);

    foreach (range(1, 3) as $i) {
        Record::factory()->create([
            'app_id' => $app->id,
            'collection_id' => $collection->id,
            'data' => ['title' => "NEEDLE {$i}"],
            'acl' => ['read' => ['app_users' => [$stranger->id]]],
        ]);
    }

    $headers = fix02bSession($app, $user);

    $firstPage = $this->getJson("/api/apps/{$app->id}/search?q=NEEDLE", $headers)->assertOk();
    $pastEnd = $this->getJson("/api/apps/{$app->id}/search?q=NEEDLE&skip=50", $headers)->assertOk();

    expect($firstPage->json('data'))->toBeEmpty()
        ->and($pastEnd->json('data'))->toBeEmpty()
        ->and($firstPage->json('meta.total'))->toBe(0)
        ->and($pastEnd->json('meta.total'))->toBe(0);
});

test('a master key still gets an exact search total', function (): void {
    $app = App::factory()->create();
    $collection = fix02bCollection($app, null, 'prices');
    $master = AppKey::factory()->ofType(AppKeyType::MasterKey)->create(['app_id' => $app->id]);

    foreach (range(1, 3) as $i) {
        Record::factory()->create([
            'app_id' => $app->id,
            'collection_id' => $collection->id,
            'data' => ['title' => "NEEDLE {$i}"],
        ]);
    }

    $this->getJson("/api/apps/{$app->id}/search?q=NEEDLE", ['X-Mozia-App-Key' => $master->rawKey])
        ->assertOk()
        ->assertJsonPath('meta.total', 3);
});

test('search does not confirm a collection id belonging to another app', function (): void {
    $appA = App::factory()->create();
    $appB = App::factory()->create();
    $collectionB = fix02bCollection($appB, fix02bAll(), 'otherapp');
    fix02bCollection($appA, ['read' => true], 'mine');
    $user = AppUser::factory()->create(['app_id' => $appA->id]);
    $headers = fix02bSession($appA, $user);

    // Both answer the same way: an id from another app must be indistinguishable from
    // one that does not exist.
    $foreign = $this->getJson("/api/apps/{$appA->id}/search?q=x&collection_id={$collectionB->id}", $headers);
    $missing = $this->getJson("/api/apps/{$appA->id}/search?q=x&collection_id=999999", $headers);

    expect($foreign->status())->toBe($missing->status());
});

/*
|--------------------------------------------------------------------------
| A grant that would not grant is not accepted
|--------------------------------------------------------------------------
*/

/**
 * The stored permissions map, keys sorted. MySQL's JSON type normalises key order (shorter
 * keys first), so `read` comes back before `create` there; the order carries no meaning,
 * the values and their types do, and toBe() still checks those strictly (true is not '1').
 */
function fix02bStoredPermissions(Collection $collection): mixed
{
    $permissions = $collection->fresh()->app_user_permissions;

    if (is_array($permissions)) {
        ksort($permissions);
    }

    return $permissions;
}

test('a truthy string permission is stored as a real boolean and actually grants', function (): void {
    $app = App::factory()->create();
    $collection = fix02bCollection($app, null, 'notes');
    $user = AppUser::factory()->create(['app_id' => $app->id]);
    $key = AppKey::factory()->ofType(AppKeyType::MasterKey)->create(['app_id' => $app->id]);

    $this->putJson("/api/apps/{$app->id}/collections/{$collection->id}", [
        'app_user_permissions' => ['create' => '1', 'read' => 'true'],
    ], ['X-Mozia-App-Key' => $key->rawKey])->assertOk();

    expect(fix02bStoredPermissions($collection))->toBe(['create' => true, 'read' => true]);

    $this->postJson(fix02bUrl($app, $collection), ['data' => ['title' => 'one']], fix02bSession($app, $user))
        ->assertCreated();
});

test('a falsy string permission is stored as false and grants nothing', function (): void {
    $app = App::factory()->create();
    $collection = fix02bCollection($app, null, 'notes');
    $user = AppUser::factory()->create(['app_id' => $app->id]);
    $key = AppKey::factory()->ofType(AppKeyType::MasterKey)->create(['app_id' => $app->id]);

    $this->putJson("/api/apps/{$app->id}/collections/{$collection->id}", [
        'app_user_permissions' => ['create' => '0', 'read' => 'false'],
    ], ['X-Mozia-App-Key' => $key->rawKey])->assertOk();

    expect(fix02bStoredPermissions($collection))->toBe(['create' => false, 'read' => false]);

    $this->postJson(fix02bUrl($app, $collection), ['data' => ['title' => 'one']], fix02bSession($app, $user))
        ->assertNotFound();
});

test('search counts only readable matches, even when the match set is large', function (): void {
    config(['mozia.search.max_exact_total' => 2]);

    $app = App::factory()->create();
    $collection = fix02bCollection($app, ['read' => true], 'notes');
    $user = AppUser::factory()->create(['app_id' => $app->id]);
    $stranger = AppUser::factory()->create(['app_id' => $app->id]);

    foreach (range(1, 3) as $i) {
        Record::factory()->create([
            'app_id' => $app->id,
            'collection_id' => $collection->id,
            'data' => ['title' => "NEEDLE {$i}"],
            'acl' => ['read' => ['app_users' => [$stranger->id]]],
        ]);
    }

    // Never the pre-ACL count of 3. A1: the record ACL and the hidden-field check are now
    // part of the query, so the count is exact whatever the size of the raw match set, and
    // `max_exact_total` (set low above) no longer bounds anything (A1SearchAuthorizationTest).
    $this->getJson("/api/apps/{$app->id}/search?q=NEEDLE", fix02bSession($app, $user))
        ->assertOk()
        ->assertJsonPath('data', [])
        ->assertJsonPath('meta.total', 0);
});
