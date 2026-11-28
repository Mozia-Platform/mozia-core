<?php

use App\Enums\AppKeyType;
use App\Events\RecordCreated;
use App\Realtime\RealtimeCredentialReference;
use App\Realtime\RealtimeEventBroadcaster;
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

/**
 * A7 — a secret key that may update every record of its app may also read them.
 *
 * Non-master keys read only records with no `read` grant. Every record an app user creates
 * carries one (the owner default since 1.0.0, and since F4 every ACL shape), so a backend
 * holding a rest_api_key could not GET, list, include, search or receive realtime events
 * for any app-user record -- yet the same key could PATCH or DELETE it, and the PATCH
 * response returned it in full. Trusted backends were pushed onto the master key.
 *
 * A secret key of the app that holds both records.read and records.update now reads every
 * record of its app on every read path. Public keys, the read-only `read` key, a secret key
 * scoped without records.update and keys of another app keep the old rule.
 */
dataset('a7 writable secret key types', [
    'rest api key' => AppKeyType::RestApiKey,
    'write api key' => AppKeyType::Write,
    'admin api key' => AppKeyType::Admin,
]);

dataset('a7 public key types', [
    'javascript key' => AppKeyType::JavascriptKey,
    'client key' => AppKeyType::ClientKey,
    'dotnet key' => AppKeyType::DotnetKey,
]);

function a7Key(App $app, AppKeyType $type, ?array $scopes = null): AppKey
{
    return AppKey::factory()->ofType($type)->create(['app_id' => $app->id, 'scopes' => $scopes]);
}

function a7Headers(AppKey $key): array
{
    return ['X-Mozia-App-Key' => $key->rawKey];
}

function a7Session(App $app, AppUser $appUser): array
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

function a7Url(App $app, Collection $collection, ?Record $record = null): string
{
    $base = "/api/apps/{$app->id}/collections/{$collection->id}/records";

    return $record ? "{$base}/{$record->id}" : $base;
}

/**
 * `notes` is open to app users and to public-key reads. `owned` is the shape every
 * app-user write produces: an owner-only read and write grant. `open` carries no ACL.
 * `comments` relates to notes, for includes.
 *
 * @return array{app: App, notes: Collection, comments: Collection, owner: AppUser, owned: Record, open: Record}
 */
function a7Fixture(): array
{
    $app = App::factory()->create();
    $all = ['create' => true, 'read' => true, 'update' => true, 'delete' => true];

    $notes = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'notes',
        'app_user_permissions' => $all,
        'public_key_permissions' => ['read' => true],
        'schema' => ['fields' => [['name' => 'title', 'type' => 'string']]],
    ]);
    $comments = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'comments',
        'app_user_permissions' => $all,
        'public_key_permissions' => ['read' => true],
        'schema' => ['fields' => [
            ['name' => 'body', 'type' => 'string'],
            ['name' => 'note', 'type' => 'relation', 'target_collection' => 'notes', 'mode' => 'one'],
        ]],
    ]);

    $owner = AppUser::factory()->create(['app_id' => $app->id]);

    $owned = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $notes->id,
        'created_by' => $owner->id,
        'data' => ['title' => 'A7-OWNED'],
        'acl' => ['read' => ['app_users' => [$owner->id]], 'write' => ['app_users' => [$owner->id]]],
    ]);
    $open = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $notes->id,
        'data' => ['title' => 'A7-OPEN'],
        'acl' => null,
    ]);

    return compact('app', 'notes', 'comments', 'owner', 'owned', 'open');
}

/*
|--------------------------------------------------------------------------
| Positive: a writable secret key reads app-user records on every REST path
|--------------------------------------------------------------------------
*/

test('a writable secret key reads a record an app user created through the api', function (AppKeyType $type): void {
    ['app' => $app, 'notes' => $notes, 'owner' => $owner] = a7Fixture();

    $id = $this->postJson(a7Url($app, $notes), ['data' => ['title' => 'A7-VIA-API']], a7Session($app, $owner))
        ->assertCreated()
        ->json('data.id');

    $this->getJson(a7Url($app, $notes).'/'.$id, a7Headers(a7Key($app, $type)))
        ->assertOk()
        ->assertJsonPath('data.data.title', 'A7-VIA-API');
})->with('a7 writable secret key types');

test('a writable secret key lists owner-scoped records with an honest total', function (AppKeyType $type): void {
    ['app' => $app, 'notes' => $notes] = a7Fixture();

    $response = $this->getJson(a7Url($app, $notes).'?limit=50', a7Headers(a7Key($app, $type)))->assertOk();

    expect(collect($response->json('data'))->pluck('data.title')->sort()->values()->all())->toBe(['A7-OPEN', 'A7-OWNED'])
        ->and($response->json('meta.total'))->toBe(2);
})->with('a7 writable secret key types');

test('a writable secret key resolves an include to an owner-scoped record', function (): void {
    ['app' => $app, 'notes' => $notes, 'comments' => $comments, 'owned' => $owned] = a7Fixture();
    $comment = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $comments->id,
        'data' => ['body' => 'hi', 'note' => $owned->id],
        'acl' => null,
    ]);

    $this->getJson(a7Url($app, $comments, $comment).'?include=note', a7Headers(a7Key($app, AppKeyType::RestApiKey)))
        ->assertOk()
        ->assertJsonPath('data.included.note.id', $owned->id)
        ->assertJsonPath('data.included.note.data.title', 'A7-OWNED');
});

test('a writable secret key finds an owner-scoped record through search', function (): void {
    ['app' => $app] = a7Fixture();

    $response = $this->getJson("/api/apps/{$app->id}/search?q=A7-OWNED", a7Headers(a7Key($app, AppKeyType::RestApiKey)))
        ->assertOk();

    expect(collect($response->json('data'))->pluck('data.title')->all())->toBe(['A7-OWNED']);
});

test('what a writable secret key reads is what its update returns', function (): void {
    ['app' => $app, 'notes' => $notes, 'owned' => $owned] = a7Fixture();
    $headers = a7Headers(a7Key($app, AppKeyType::RestApiKey));

    // The update was never ACL-bound for this key; now the read agrees with it.
    $patched = $this->patchJson(a7Url($app, $notes, $owned), ['data' => ['title' => 'A7-PATCHED']], $headers)
        ->assertOk()
        ->json('data');

    $read = $this->getJson(a7Url($app, $notes, $owned), $headers)->assertOk()->json('data');

    expect($read['data'])->toBe($patched['data'])
        ->and($read['data']['title'])->toBe('A7-PATCHED');
});

/*
|--------------------------------------------------------------------------
| Negative controls: everyone else keeps the "no read grant only" rule
|--------------------------------------------------------------------------
*/

test('a public key still cannot read an owner-scoped record on a public-read collection', function (AppKeyType $type): void {
    ['app' => $app, 'notes' => $notes, 'owned' => $owned] = a7Fixture();
    $headers = a7Headers(a7Key($app, $type));

    $this->getJson(a7Url($app, $notes, $owned), $headers)->assertNotFound();

    $listing = $this->getJson(a7Url($app, $notes).'?limit=50', $headers)->assertOk();
    expect(collect($listing->json('data'))->pluck('data.title')->all())->toBe(['A7-OPEN'])
        ->and($listing->json('meta.total'))->toBe(1);

    $search = $this->getJson("/api/apps/{$app->id}/search?q=A7-OWNED", $headers)->assertOk();
    expect($search->json('data'))->toBeEmpty();
})->with('a7 public key types');

test('a read-only secret key still cannot read an owner-scoped record', function (): void {
    ['app' => $app, 'notes' => $notes, 'owned' => $owned, 'open' => $open] = a7Fixture();
    $headers = a7Headers(a7Key($app, AppKeyType::Read));

    $this->getJson(a7Url($app, $notes, $owned), $headers)->assertNotFound();
    $this->getJson(a7Url($app, $notes, $open), $headers)->assertOk();

    $listing = $this->getJson(a7Url($app, $notes).'?limit=50', $headers)->assertOk();
    expect(collect($listing->json('data'))->pluck('data.title')->all())->toBe(['A7-OPEN']);
});

test('a secret key scoped without records.update still cannot read an owner-scoped record', function (): void {
    ['app' => $app, 'notes' => $notes, 'owned' => $owned, 'open' => $open] = a7Fixture();
    $headers = a7Headers(a7Key($app, AppKeyType::RestApiKey, ['records.read']));

    $this->getJson(a7Url($app, $notes, $owned), $headers)->assertNotFound();
    $this->getJson(a7Url($app, $notes, $open), $headers)->assertOk();
});

test('a writable secret key of another app cannot read the record', function (): void {
    ['app' => $app, 'notes' => $notes, 'owned' => $owned] = a7Fixture();
    $foreign = a7Key(App::factory()->create(), AppKeyType::RestApiKey);

    $response = $this->getJson(a7Url($app, $notes, $owned), a7Headers($foreign));

    expect($response->status())->toBeIn([401, 403, 404])
        ->and((string) $response->getContent())->not->toContain('A7-OWNED');
});

test('an include still resolves an owner-scoped record to nothing for a read-only key', function (): void {
    ['app' => $app, 'comments' => $comments, 'owned' => $owned] = a7Fixture();
    $comment = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $comments->id,
        'data' => ['body' => 'hi', 'note' => $owned->id],
        'acl' => null,
    ]);

    $body = $this->getJson(a7Url($app, $comments, $comment).'?include=note', a7Headers(a7Key($app, AppKeyType::Read)))
        ->assertOk()
        ->getContent();

    expect($body)->not->toContain('A7-OWNED');
});

/*
|--------------------------------------------------------------------------
| Realtime follows the REST rule for these keys
|--------------------------------------------------------------------------
*/

function a7Subscribe(App $app, Collection $collection, AppKey $key, string $suffix): void
{
    app(RealtimeSubscriptionManager::class)->subscribe(new RealtimeSubscription(
        id: "sub_a7_{$suffix}",
        appId: $app->id,
        collectionId: $collection->id,
        connectionId: "conn_a7_{$suffix}",
        channelToken: "a7-channel-{$suffix}-1234567890123456789012345678",
        queryDto: new QueryDTO,
        credential: new RealtimeCredentialReference('app_key', $key->id),
        createdAt: now()->toISOString(),
    ));
}

test('a writable secret key receives realtime events for owner-scoped records', function (): void {
    enableRealtimeTransport();
    Event::fake([RealtimeRecordEvent::class]);
    ['app' => $app, 'notes' => $notes, 'owned' => $owned] = a7Fixture();

    a7Subscribe($app, $notes, a7Key($app, AppKeyType::RestApiKey), 'rest');

    app(RealtimeEventBroadcaster::class)->handle(new RecordCreated($app, $owned));

    Event::assertDispatched(RealtimeRecordEvent::class);
});

test('a read-only secret key still receives no realtime event for an owner-scoped record', function (): void {
    enableRealtimeTransport();
    Event::fake([RealtimeRecordEvent::class]);
    ['app' => $app, 'notes' => $notes, 'owned' => $owned] = a7Fixture();

    a7Subscribe($app, $notes, a7Key($app, AppKeyType::Read), 'read');

    app(RealtimeEventBroadcaster::class)->handle(new RecordCreated($app, $owned));

    Event::assertNotDispatched(RealtimeRecordEvent::class);
});
