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
use Modules\Records\app\Models\Record;

/**
 * N1 — a public client key never receives a record's owner id or ACL.
 *
 * `RecordResource::aclIsVisibleTo()` answered `true` for every principal that was neither
 * an app user nor a dashboard user, and a public key -- javascript_key, client_key,
 * dotnet_key, shipped inside the client for anyone to extract -- is neither. Reading a
 * record it may read, it got `created_by` (the owner's app-user id) and `acl`, whose
 * grants and `field_access` map name other app users and the fields withheld from them.
 *
 * Only the metadata changes. Which records a public key may read is untouched, and so is
 * what the creator, the secret and master keys and dashboard members receive.
 */
dataset('n1 public key types', [
    'javascript key' => AppKeyType::JavascriptKey,
    'client key' => AppKeyType::ClientKey,
    'dotnet key' => AppKeyType::DotnetKey,
]);

dataset('n1 server key types', [
    'rest api key' => AppKeyType::RestApiKey,
    'master key' => AppKeyType::MasterKey,
    'read-only api key' => AppKeyType::Read,
]);

function n1Session(App $app, AppUser $appUser): array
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

function n1Key(App $app, AppKeyType $type): array
{
    return ['X-Mozia-App-Key' => AppKey::factory()->ofType($type)->create(['app_id' => $app->id])->rawKey];
}

function n1Url(App $app, Collection $collection, ?Record $record = null): string
{
    $base = "/api/apps/{$app->id}/collections/{$collection->id}/records";

    return $record ? "{$base}/{$record->id}" : $base;
}

/**
 * A collection open to public-key and app-user reads, holding one record an app user
 * owns and a public key may read: it carries no `read` grant (the SEC-PUBKEY-01 shape),
 * a write grant naming its owner and a field ACL naming another app user.
 *
 * @return array{app: App, collection: Collection, owner: AppUser, other: AppUser, record: Record, admin: User}
 */
function n1Fixture(): array
{
    $admin = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $admin->id]);
    $app->users()->attach($admin->id, ['role' => 'admin']);

    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'notes',
        'schema' => null,
        'app_user_permissions' => ['create' => true, 'read' => true, 'update' => true, 'delete' => true],
        'public_key_permissions' => ['read' => true],
    ]);

    $owner = AppUser::factory()->create(['app_id' => $app->id]);
    $other = AppUser::factory()->create(['app_id' => $app->id]);

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'created_by' => $owner->id,
        'data' => ['title' => 'N1-TITLE'],
        'acl' => [
            'write' => ['app_users' => [$owner->id]],
            'field_access' => ['hidden_fields' => ['app_users' => [(string) $other->id => ['salary']]]],
        ],
    ]);

    return compact('app', 'collection', 'owner', 'other', 'record', 'admin');
}

/** No owner id, no ACL, no ownership verdict -- anywhere in the body. */
function n1AssertNoRecordMetadata(TestResponse $response): void
{
    $body = (string) $response->getContent();

    expect($body)->not->toContain('"created_by"')
        ->and($body)->not->toContain('"acl"')
        ->and($body)->not->toContain('"is_owner"')
        ->and($body)->not->toContain('field_access')
        ->and($body)->not->toContain('hidden_fields');
}

/*
|--------------------------------------------------------------------------
| Public keys: the record, without the metadata
|--------------------------------------------------------------------------
*/

test('a public key reading a record gets neither the owner id nor the acl', function (AppKeyType $type): void {
    ['app' => $app, 'collection' => $collection, 'record' => $record] = n1Fixture();

    $response = $this->getJson(n1Url($app, $collection, $record), n1Key($app, $type))
        ->assertOk()
        ->assertJsonPath('data.id', $record->id)
        ->assertJsonPath('data.data.title', 'N1-TITLE')
        ->assertJsonMissingPath('data.created_by')
        ->assertJsonMissingPath('data.acl')
        ->assertJsonMissingPath('data.is_owner');

    n1AssertNoRecordMetadata($response);
})->with('n1 public key types');

test('a public key listing a collection gets neither the owner id nor the acl', function (AppKeyType $type): void {
    ['app' => $app, 'collection' => $collection, 'record' => $record] = n1Fixture();

    $response = $this->getJson(n1Url($app, $collection), n1Key($app, $type))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $record->id)
        ->assertJsonMissingPath('data.0.created_by')
        ->assertJsonMissingPath('data.0.acl')
        ->assertJsonMissingPath('data.0.is_owner');

    n1AssertNoRecordMetadata($response);
})->with('n1 public key types');

test('a public key searching gets neither the owner id nor the acl', function (AppKeyType $type): void {
    ['app' => $app, 'record' => $record] = n1Fixture();

    $response = $this->getJson("/api/apps/{$app->id}/search?q=N1-TITLE", n1Key($app, $type))
        ->assertOk()
        ->assertJsonPath('data.0.id', $record->id);

    n1AssertNoRecordMetadata($response);
})->with('n1 public key types');

test('a public key resolving an include gets no owner id or acl for either record', function (AppKeyType $type): void {
    ['app' => $app, 'owner' => $owner, 'other' => $other] = n1Fixture();

    $authors = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'authors',
        'schema' => null,
        'public_key_permissions' => ['read' => true],
    ]);
    $posts = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'posts',
        'public_key_permissions' => ['read' => true],
        'schema' => ['fields' => [
            ['name' => 'title', 'type' => 'string', 'required' => true],
            ['name' => 'author', 'type' => 'relation', 'target_collection' => 'authors', 'mode' => 'one'],
        ]],
    ]);

    $author = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $authors->id,
        'created_by' => $owner->id,
        'data' => ['name' => 'N1-AUTHOR'],
        'acl' => ['write' => ['app_users' => [$owner->id, $other->id]]],
    ]);
    $post = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $posts->id,
        'created_by' => $owner->id,
        'data' => ['title' => 'N1-POST', 'author' => $author->id],
        'acl' => ['write' => ['app_users' => [$owner->id]]],
    ]);

    $show = $this->getJson(n1Url($app, $posts, $post).'?include=author', n1Key($app, $type))
        ->assertOk()
        ->assertJsonPath('data.included.author.id', $author->id)
        ->assertJsonPath('data.included.author.data.name', 'N1-AUTHOR');

    n1AssertNoRecordMetadata($show);

    $index = $this->getJson(n1Url($app, $posts).'?include=author', n1Key($app, $type))
        ->assertOk()
        ->assertJsonPath('data.0.included.author.id', $author->id);

    n1AssertNoRecordMetadata($index);
})->with('n1 public key types');

test('hiding the metadata changes nothing about which records a public key reads', function (): void {
    ['app' => $app, 'collection' => $collection, 'owner' => $owner, 'record' => $readable] = n1Fixture();

    // A record with a `read` grant stays out of a public key's reach, exactly as before.
    $granted = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'created_by' => $owner->id,
        'acl' => ['read' => ['app_users' => [$owner->id]]],
    ]);
    $headers = n1Key($app, AppKeyType::JavascriptKey);

    $this->getJson(n1Url($app, $collection), $headers)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $readable->id);

    $this->getJson(n1Url($app, $collection, $granted), $headers)->assertNotFound();
});

/*
|--------------------------------------------------------------------------
| Everyone else: unchanged
|--------------------------------------------------------------------------
*/

/**
 * The ACL exactly as n1Fixture() stored it. JsonResource's filter used to pass every
 * all-numeric-keyed array through array_values(), so the id-keyed `field_access` map
 * reached even the principals allowed to see it as `[["salary"]]`, the id gone.
 *
 * @return array<string, mixed>
 */
function n1StoredAcl(AppUser $owner, AppUser $other): array
{
    return [
        'write' => ['app_users' => [$owner->id]],
        'field_access' => ['hidden_fields' => ['app_users' => [$other->id => ['salary']]]],
    ];
}

/** The field ACL is a JSON object keyed by the other user's id, not a list. */
function n1AssertIdKeyedFieldAccess(TestResponse $response, AppUser $other): void
{
    expect((string) $response->getContent())
        ->toContain('"hidden_fields":{"app_users":{"'.$other->id.'":["salary"]}}');
}

test('the creator still sees the acl, the owner id and that they own the record', function (): void {
    ['app' => $app, 'collection' => $collection, 'owner' => $owner, 'other' => $other, 'record' => $record] = n1Fixture();
    $headers = n1Session($app, $owner);

    $show = $this->getJson(n1Url($app, $collection, $record), $headers)
        ->assertOk()
        ->assertJsonPath('data.is_owner', true)
        ->assertJsonPath('data.created_by', $owner->id)
        ->assertJsonPath('data.acl.write.app_users', [$owner->id])
        ->assertJsonPath('data.acl.field_access.hidden_fields.app_users.'.$other->id, ['salary'])
        ->assertJsonPath('data.acl', n1StoredAcl($owner, $other));

    n1AssertIdKeyedFieldAccess($show, $other);

    // A listing is filtered twice, per record and again by the resource collection.
    $index = $this->getJson(n1Url($app, $collection), $headers)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.is_owner', true)
        ->assertJsonPath('data.0.acl', n1StoredAcl($owner, $other));

    n1AssertIdKeyedFieldAccess($index, $other);
});

test('another app user still gets only is_owner false', function (): void {
    ['app' => $app, 'collection' => $collection, 'owner' => $owner, 'other' => $other] = n1Fixture();

    // An explicit grant, so the record stays readable to the other user whatever the
    // default for an ACL without a read key becomes.
    $shared = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'created_by' => $owner->id,
        'acl' => ['read' => ['app_users' => [$owner->id, $other->id]], 'write' => ['app_users' => [$owner->id]]],
    ]);

    $this->getJson(n1Url($app, $collection, $shared), n1Session($app, $other))
        ->assertOk()
        ->assertJsonPath('data.is_owner', false)
        ->assertJsonMissingPath('data.created_by')
        ->assertJsonMissingPath('data.acl');
});

test('a server-side key still sees the acl and the owner id, and no ownership verdict', function (AppKeyType $type): void {
    ['app' => $app, 'collection' => $collection, 'owner' => $owner, 'other' => $other, 'record' => $record] = n1Fixture();
    $headers = n1Key($app, $type);

    $this->getJson(n1Url($app, $collection, $record), $headers)
        ->assertOk()
        ->assertJsonPath('data.created_by', $owner->id)
        ->assertJsonPath('data.acl.write.app_users', [$owner->id])
        ->assertJsonPath('data.acl', n1StoredAcl($owner, $other))
        ->assertJsonMissingPath('data.is_owner');

    $this->getJson(n1Url($app, $collection), $headers)
        ->assertOk()
        ->assertJsonPath('data.0.created_by', $owner->id)
        ->assertJsonPath('data.0.acl.write.app_users', [$owner->id])
        ->assertJsonPath('data.0.acl', n1StoredAcl($owner, $other));
})->with('n1 server key types');

test('a dashboard member who manages the record still sees the acl over the api', function (): void {
    ['app' => $app, 'collection' => $collection, 'owner' => $owner, 'other' => $other, 'record' => $record, 'admin' => $admin] = n1Fixture();

    $this->actingAs($admin, 'sanctum')
        ->getJson(n1Url($app, $collection, $record))
        ->assertOk()
        ->assertJsonPath('data.created_by', $owner->id)
        ->assertJsonPath('data.acl.write.app_users', [$owner->id])
        ->assertJsonPath('data.acl', n1StoredAcl($owner, $other));
});

test('a read-only dashboard member still receives no acl over the api', function (): void {
    ['app' => $app, 'collection' => $collection, 'record' => $record] = n1Fixture();

    $reader = User::factory()->create();
    AppRole::query()->updateOrCreate(['app_id' => $app->id, 'slug' => 'reader'], [
        'name' => 'Reader',
        'is_system' => false,
        'permissions' => [Permission::RecordsRead->value => true],
    ]);
    $app->users()->attach($reader->id, ['role' => 'reader']);

    $this->actingAs($reader, 'sanctum')
        ->getJson(n1Url($app, $collection, $record))
        ->assertOk()
        ->assertJsonMissingPath('data.created_by')
        ->assertJsonMissingPath('data.acl');
});
