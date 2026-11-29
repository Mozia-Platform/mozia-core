<?php

use App\Enums\AppKeyType;
use App\Support\Security\AppKeyCapabilityRegistry;
use Illuminate\Testing\TestResponse;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/**
 * A7 — API key permission matrix for the record routes.
 *
 * Pins the authorization contract of Core 1.1.1 as it is, so that any change to it is a
 * deliberate edit of this file. It adds no rule of its own: every expectation below is
 * the existing behaviour, already asserted piecemeal by FIX-02, FIX-02B.1, F4, F6, N1,
 * N4, REL-03, Phase 0 and the SDK key tests.
 *
 * Key classes, from AppKeyCapabilityRegistry::TYPE_CAPABILITIES (records.* only):
 *
 *   public      client_key, javascript_key, dotnet_key   records.read
 *   read-only   read                                     records.read
 *   writer      rest_api_key, write, admin               records.read/create/update/delete
 *   master      master_key                               all four; bypasses the record ACL
 *   no-records  file_key, webhook_key                    none
 *
 * The contract, per class:
 *
 * - AuthenticateAppUser refuses a key whose type (or scopes) lacks the route capability
 *   with 403 FORBIDDEN, before the record is looked up. Public and read-only keys are
 *   told "This API key only has read access." on every write.
 * - A key of another app gets 403 "API key does not belong to this application.".
 * - Reads by any key other than the master key return only records with no `read` grant
 *   (RecordAuthorizationService::canKeyRead, RecordReadScope UNRESTRICTED_ONLY). A record
 *   an app user creates is owner-scoped (F4 default), and `read.public: true` is a grant,
 *   so both are 404 on show and absent from the listing for every such key.
 * - Public keys also need the collection's `public_key_permissions.read`; without it the
 *   listing and every show are 404. Secret keys reach every collection.
 * - Writes by key are not bound by the record ACL: a writer or master key updates and
 *   deletes every record of its app (Gate::before answers by route capability alone).
 * - N1: public keys never receive `created_by` or `acl`; secret keys do. N4: public keys
 *   never receive a field named in `hidden_fields`; secret keys receive every field.
 * - Per-key scopes narrow a non-master key; the master key ignores them.
 */
const AKM_SECRET = 'AKM-SECRET-SALARY';

dataset('akm key types', [
    'client_key (public)' => [AppKeyType::ClientKey],
    'javascript_key (public)' => [AppKeyType::JavascriptKey],
    'dotnet_key (public)' => [AppKeyType::DotnetKey],
    'read (read-only)' => [AppKeyType::Read],
    'rest_api_key (writer)' => [AppKeyType::RestApiKey],
    'write (writer)' => [AppKeyType::Write],
    'admin (writer)' => [AppKeyType::Admin],
    'master_key (master)' => [AppKeyType::MasterKey],
    'file_key (no records capability)' => [AppKeyType::FileKey],
    'webhook_key (no records capability)' => [AppKeyType::WebhookKey],
]);

dataset('akm record-reading key types', [
    'client_key (public)' => [AppKeyType::ClientKey],
    'javascript_key (public)' => [AppKeyType::JavascriptKey],
    'dotnet_key (public)' => [AppKeyType::DotnetKey],
    'read (read-only)' => [AppKeyType::Read],
    'rest_api_key (writer)' => [AppKeyType::RestApiKey],
    'write (writer)' => [AppKeyType::Write],
    'admin (writer)' => [AppKeyType::Admin],
    'master_key (master)' => [AppKeyType::MasterKey],
]);

dataset('akm collection states', [
    'collection open to public keys' => [true],
    'collection closed to public keys' => [false],
]);

dataset('akm record kinds', [
    'server row, no acl' => ['server'],
    'app-user row, owner-only (F4 default)' => ['user'],
    'app-user row, read.public true' => ['public'],
]);

dataset('akm update methods', ['PUT', 'PATCH']);

function akmClass(AppKeyType $type): string
{
    return match ($type) {
        AppKeyType::ClientKey, AppKeyType::JavascriptKey, AppKeyType::DotnetKey => 'public',
        AppKeyType::Read => 'read-only',
        AppKeyType::RestApiKey, AppKeyType::Write, AppKeyType::Admin => 'writer',
        AppKeyType::MasterKey => 'master',
        AppKeyType::FileKey, AppKeyType::WebhookKey => 'no-records',
        AppKeyType::ApplicationId => throw new LogicException('The application id is not a credential.'),
    };
}

function akmKey(App $app, AppKeyType $type, ?array $scopes = null): array
{
    return ['X-Mozia-App-Key' => AppKey::factory()->ofType($type)->create([
        'app_id' => $app->id,
        'scopes' => $scopes,
    ])->rawKey];
}

function akmSession(App $app, AppUser $appUser): array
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

function akmUrl(App $app, Collection $collection, ?Record $record = null): string
{
    $base = "/api/apps/{$app->id}/collections/{$collection->id}/records";

    return $record ? "{$base}/{$record->id}" : $base;
}

/**
 * One collection, open to app users (FIX-02B) and, when asked, to public-key reads
 * (FIX-02B.1), holding one record of each kind:
 *
 * - server: written the way a server key writes, no ACL and no owner;
 * - user:   created by an app user through the API with no ACL, so owner-only (F4);
 * - public: created by an app user through the API with `read.public: true`.
 *
 * @return array{app: App, collection: Collection, owner: AppUser, records: array<string, Record>}
 */
function akmFixture(bool $openToPublicKeys = true): array
{
    $app = App::factory()->create();
    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'app_user_permissions' => ['create' => true, 'read' => true, 'update' => true, 'delete' => true],
        'public_key_permissions' => $openToPublicKeys ? ['read' => true] : null,
    ]);
    $owner = AppUser::factory()->create(['app_id' => $app->id]);
    $session = akmSession($app, $owner);

    $server = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'AKM-SERVER'],
        'acl' => null,
    ]);

    $userId = test()->postJson(akmUrl($app, $collection), ['data' => ['title' => 'AKM-USER']], $session)
        ->assertCreated()->json('data.id');
    $publicId = test()->postJson(akmUrl($app, $collection), [
        'data' => ['title' => 'AKM-PUBLIC'],
        'acl' => ['read' => ['public' => true], 'write' => ['app_users' => [$owner->id]]],
    ], $session)->assertCreated()->json('data.id');

    $user = Record::query()->findOrFail($userId);
    $public = Record::query()->findOrFail($publicId);

    // The shapes this matrix is about (Fix02SdkWriteAuthTest, F4FailClosedAclTest).
    expect($server->acl)->toBeNull()
        ->and($server->created_by)->toBeNull()
        ->and($user->acl)->toBe([
            'read' => ['app_users' => [$owner->id]],
            'write' => ['app_users' => [$owner->id]],
        ])
        ->and($public->acl['read'])->toBe(['public' => true]);

    return [
        'app' => $app,
        'collection' => $collection,
        'owner' => $owner,
        'records' => ['server' => $server, 'user' => $user, 'public' => $public],
    ];
}

function akmTitle(string $kind): string
{
    return match ($kind) {
        'server' => 'AKM-SERVER',
        'user' => 'AKM-USER',
        'public' => 'AKM-PUBLIC',
    };
}

/** The refusal AuthenticateAppUser gives a public or read-only key on a write route. */
function akmAssertReadOnlyRefusal(TestResponse $response): void
{
    $response->assertForbidden()
        ->assertJsonPath('success', false)
        ->assertJsonPath('code', 'FORBIDDEN')
        ->assertJsonPath('message', 'This API key only has read access.');
}

/** The refusal AuthenticateAppUser gives a key whose type lacks the route capability. */
function akmAssertCapabilityRefusal(TestResponse $response): void
{
    $response->assertForbidden()
        ->assertJsonPath('success', false)
        ->assertJsonPath('code', 'FORBIDDEN');
}

/*
|--------------------------------------------------------------------------
| The classes this matrix assumes are the registry's
|--------------------------------------------------------------------------
*/

test('each key type carries the records capabilities and secrecy its class assumes', function (AppKeyType $type): void {
    $records = ['records.read', 'records.create', 'records.update', 'records.delete'];
    $held = array_values(array_intersect($records, app(AppKeyCapabilityRegistry::class)->capabilitiesFor($type)));

    [$expectedRecords, $expectedSecret] = match (akmClass($type)) {
        'public' => [['records.read'], false],
        'read-only' => [['records.read'], true],
        'writer', 'master' => [$records, true],
        'no-records' => [[], true],
    };

    expect($held)->toBe($expectedRecords)
        ->and($type->isSecret())->toBe($expectedSecret)
        ->and($type->bypassesAcl())->toBe($type === AppKeyType::MasterKey);
})->with('akm key types');

/*
|--------------------------------------------------------------------------
| List
|--------------------------------------------------------------------------
*/

test('the listing returns exactly the records the key reads', function (AppKeyType $type, bool $openToPublicKeys): void {
    $f = akmFixture($openToPublicKeys);
    $response = $this->getJson(akmUrl($f['app'], $f['collection']), akmKey($f['app'], $type));

    $class = akmClass($type);

    if ($class === 'no-records') {
        akmAssertCapabilityRefusal($response);

        return;
    }

    if ($class === 'public' && ! $openToPublicKeys) {
        $response->assertNotFound();

        return;
    }

    $expected = $class === 'master'
        ? [$f['records']['server']->id, $f['records']['user']->id, $f['records']['public']->id]
        : [$f['records']['server']->id];
    sort($expected);

    $ids = collect($response->assertOk()->json('data'))->pluck('id')->sort()->values()->all();

    expect($ids)->toBe($expected);
})->with('akm key types')->with('akm collection states');

/*
|--------------------------------------------------------------------------
| Show
|--------------------------------------------------------------------------
*/

test('a single record is shown only when the key reads it', function (AppKeyType $type, bool $openToPublicKeys, string $kind): void {
    $f = akmFixture($openToPublicKeys);
    $record = $f['records'][$kind];
    $response = $this->getJson(akmUrl($f['app'], $f['collection'], $record), akmKey($f['app'], $type));

    $class = akmClass($type);

    if ($class === 'no-records') {
        akmAssertCapabilityRefusal($response);

        return;
    }

    $readable = match ($class) {
        'master' => true,
        'public' => $openToPublicKeys && $kind === 'server',
        default => $kind === 'server',
    };

    if (! $readable) {
        // 404, not 403: a 403 would confirm an id the listing hides (RecordController::show).
        $response->assertNotFound();

        return;
    }

    $response->assertOk()
        ->assertJsonPath('data.id', $record->id)
        ->assertJsonPath('data.data.title', akmTitle($kind));
})->with('akm key types')->with('akm collection states')->with('akm record kinds');

/*
|--------------------------------------------------------------------------
| Create
|--------------------------------------------------------------------------
*/

test('only writer and master keys create, and a key write records no owner and no acl', function (AppKeyType $type, bool $openToPublicKeys): void {
    $f = akmFixture($openToPublicKeys);
    $before = Record::query()->count();

    $response = $this->postJson(akmUrl($f['app'], $f['collection']), ['data' => ['title' => 'AKM-NEW']], akmKey($f['app'], $type));

    switch (akmClass($type)) {
        case 'public':
        case 'read-only':
            akmAssertReadOnlyRefusal($response);
            expect(Record::query()->count())->toBe($before);
            break;

        case 'no-records':
            akmAssertCapabilityRefusal($response);
            expect(Record::query()->count())->toBe($before);
            break;

        default:
            $id = $response->assertCreated()->assertJsonPath('data.data.title', 'AKM-NEW')->json('data.id');
            $created = Record::query()->findOrFail($id);

            expect(Record::query()->count())->toBe($before + 1)
                ->and($created->created_by)->toBeNull()
                ->and($created->acl)->toBeNull();
    }
})->with('akm key types')->with('akm collection states');

/*
|--------------------------------------------------------------------------
| Update
|--------------------------------------------------------------------------
|
| Writes by key are authorized by route capability alone, so a writer key updates every
| record of its app, the owner-only and read.public rows it cannot GET included. Only the
| status and the stored value are pinned here. What the 200 body contains for a record the
| key cannot GET is a KNOWN LIMITATION under review (A7: the update response is the full
| RecordResource), not a contract, and is deliberately left unasserted.
*/

test('only writer and master keys update, and they update every record of their app', function (AppKeyType $type, string $kind, string $method): void {
    $f = akmFixture();
    $record = $f['records'][$kind];

    $response = $this->json($method, akmUrl($f['app'], $f['collection'], $record), ['data' => ['title' => 'AKM-EDITED']], akmKey($f['app'], $type));

    switch (akmClass($type)) {
        case 'public':
        case 'read-only':
            akmAssertReadOnlyRefusal($response);
            expect($record->fresh()->data['title'])->toBe(akmTitle($kind));
            break;

        case 'no-records':
            akmAssertCapabilityRefusal($response);
            expect($record->fresh()->data['title'])->toBe(akmTitle($kind));
            break;

        default:
            $response->assertOk();
            expect($record->fresh()->data['title'])->toBe('AKM-EDITED')
                ->and($record->fresh()->acl)->toBe($record->acl);
    }
})->with('akm key types')->with('akm record kinds')->with('akm update methods');

/*
|--------------------------------------------------------------------------
| Delete
|--------------------------------------------------------------------------
*/

test('only writer and master keys delete, and they delete every record of their app', function (AppKeyType $type, string $kind): void {
    $f = akmFixture();
    $record = $f['records'][$kind];

    $response = $this->deleteJson(akmUrl($f['app'], $f['collection'], $record), [], akmKey($f['app'], $type));

    switch (akmClass($type)) {
        case 'public':
        case 'read-only':
            akmAssertReadOnlyRefusal($response);
            expect(Record::query()->whereKey($record->id)->exists())->toBeTrue();
            break;

        case 'no-records':
            akmAssertCapabilityRefusal($response);
            expect(Record::query()->whereKey($record->id)->exists())->toBeTrue();
            break;

        default:
            $response->assertOk()->assertJsonPath('success', true);
            expect(Record::query()->whereKey($record->id)->exists())->toBeFalse();
    }
})->with('akm key types')->with('akm record kinds');

/*
|--------------------------------------------------------------------------
| App isolation and missing credentials
|--------------------------------------------------------------------------
*/

test('a key of another app is refused on every record route', function (AppKeyType $type): void {
    $f = akmFixture();
    $other = App::factory()->create();
    $headers = akmKey($other, $type);
    $record = $f['records']['server'];
    $before = Record::query()->count();

    $responses = [
        $this->getJson(akmUrl($f['app'], $f['collection']), $headers),
        $this->getJson(akmUrl($f['app'], $f['collection'], $record), $headers),
        $this->postJson(akmUrl($f['app'], $f['collection']), ['data' => ['title' => 'AKM-FOREIGN']], $headers),
        $this->patchJson(akmUrl($f['app'], $f['collection'], $record), ['data' => ['title' => 'AKM-FOREIGN']], $headers),
        $this->deleteJson(akmUrl($f['app'], $f['collection'], $record), [], $headers),
    ];

    foreach ($responses as $response) {
        $response->assertForbidden()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'API key does not belong to this application.');
    }

    expect(Record::query()->count())->toBe($before)
        ->and($record->fresh()->data['title'])->toBe('AKM-SERVER');
})->with('akm key types');

test('a request without a valid credential is refused on every record route', function (string $credential): void {
    $f = akmFixture();
    $record = $f['records']['server'];
    $before = Record::query()->count();

    $headers = match ($credential) {
        'none' => [],
        'unknown key' => ['X-Mozia-App-Key' => 'mz_rest_'.str_repeat('x', 48)],
        'expired rest key' => ['X-Mozia-App-Key' => AppKey::factory()->ofType(AppKeyType::RestApiKey)
            ->expiresAt(now()->subMinute())->create(['app_id' => $f['app']->id])->rawKey],
        'revoked rest key' => ['X-Mozia-App-Key' => AppKey::factory()->ofType(AppKeyType::RestApiKey)
            ->revoked()->create(['app_id' => $f['app']->id])->rawKey],
    };

    $responses = [
        $this->getJson(akmUrl($f['app'], $f['collection']), $headers),
        $this->getJson(akmUrl($f['app'], $f['collection'], $record), $headers),
        $this->postJson(akmUrl($f['app'], $f['collection']), ['data' => ['title' => 'AKM-ANON']], $headers),
        $this->patchJson(akmUrl($f['app'], $f['collection'], $record), ['data' => ['title' => 'AKM-ANON']], $headers),
        $this->deleteJson(akmUrl($f['app'], $f['collection'], $record), [], $headers),
    ];

    foreach ($responses as $response) {
        $response->assertUnauthorized()->assertJsonPath('success', false);
    }

    expect(Record::query()->count())->toBe($before)
        ->and($record->fresh()->data['title'])->toBe('AKM-SERVER');
})->with(['none', 'unknown key', 'expired rest key', 'revoked rest key']);

/*
|--------------------------------------------------------------------------
| N1 and N4: what a key receives of a record it reads
|--------------------------------------------------------------------------
*/

/**
 * The N1/N4 shape: a record an app user owns that carries no `read` grant, so every key
 * reads it, with a write grant naming its owner and `salary` hidden from that owner.
 *
 * @return array{app: App, collection: Collection, ann: AppUser, record: Record}
 */
function akmPrivacyFixture(): array
{
    $app = App::factory()->create();
    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'notes',
        'schema' => null,
        'app_user_permissions' => ['create' => true, 'read' => true, 'update' => true, 'delete' => true],
        'public_key_permissions' => ['read' => true],
    ]);
    $ann = AppUser::factory()->create(['app_id' => $app->id]);

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'created_by' => $ann->id,
        'data' => ['title' => 'AKM-PRIVACY', 'salary' => AKM_SECRET],
        'acl' => [
            'write' => ['app_users' => [$ann->id]],
            'field_access' => ['hidden_fields' => ['app_users' => [(string) $ann->id => ['salary']]]],
        ],
    ]);

    return compact('app', 'collection', 'ann', 'record');
}

test('public keys get neither the owner id, the acl nor a hidden field, and secret keys get all three', function (AppKeyType $type): void {
    ['app' => $app, 'collection' => $collection, 'ann' => $ann, 'record' => $record] = akmPrivacyFixture();
    $headers = akmKey($app, $type);

    $show = $this->getJson(akmUrl($app, $collection, $record), $headers)
        ->assertOk()
        ->assertJsonPath('data.id', $record->id)
        ->assertJsonPath('data.data.title', 'AKM-PRIVACY')
        ->assertJsonMissingPath('data.is_owner');

    $index = $this->getJson(akmUrl($app, $collection), $headers)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $record->id)
        ->assertJsonMissingPath('data.0.is_owner');

    if (akmClass($type) === 'public') {
        $show->assertJsonMissingPath('data.created_by')
            ->assertJsonMissingPath('data.acl')
            ->assertJsonMissingPath('data.data.salary');
        $index->assertJsonMissingPath('data.0.created_by')
            ->assertJsonMissingPath('data.0.acl')
            ->assertJsonMissingPath('data.0.data.salary');

        expect((string) $show->getContent())->not->toContain(AKM_SECRET)
            ->and((string) $index->getContent())->not->toContain(AKM_SECRET);

        return;
    }

    $show->assertJsonPath('data.created_by', $ann->id)
        ->assertJsonPath('data.acl.write.app_users', [$ann->id])
        ->assertJsonPath('data.data.salary', AKM_SECRET);
    $index->assertJsonPath('data.0.created_by', $ann->id)
        ->assertJsonPath('data.0.acl.write.app_users', [$ann->id])
        ->assertJsonPath('data.0.data.salary', AKM_SECRET);
})->with('akm record-reading key types');

/*
|--------------------------------------------------------------------------
| Per-key scopes
|--------------------------------------------------------------------------
*/

test('scopes narrow a writer key and never widen what it reads', function (): void {
    $f = akmFixture();
    $headers = akmKey($f['app'], AppKeyType::Write, ['records.read']);

    $ids = collect($this->getJson(akmUrl($f['app'], $f['collection']), $headers)->assertOk()->json('data'))
        ->pluck('id')->all();
    expect($ids)->toBe([$f['records']['server']->id]);

    $this->getJson(akmUrl($f['app'], $f['collection'], $f['records']['user']), $headers)->assertNotFound();

    $this->postJson(akmUrl($f['app'], $f['collection']), ['data' => ['title' => 'AKM-NEW']], $headers)
        ->assertForbidden()
        ->assertJsonPath('message', 'This API key does not have the required scope: records.create.');

    $this->patchJson(akmUrl($f['app'], $f['collection'], $f['records']['user']), ['data' => ['title' => 'AKM-EDITED']], $headers)
        ->assertForbidden()
        ->assertJsonPath('message', 'This API key does not have the required scope: records.update.');

    expect($f['records']['user']->fresh()->data['title'])->toBe('AKM-USER');
});

test('a rest key scoped without records.read cannot list, and still creates', function (): void {
    $f = akmFixture();
    $headers = akmKey($f['app'], AppKeyType::RestApiKey, ['records.create']);

    $this->getJson(akmUrl($f['app'], $f['collection']), $headers)
        ->assertForbidden()
        ->assertJsonPath('message', 'This API key does not have the required scope: records.read.');

    $this->postJson(akmUrl($f['app'], $f['collection']), ['data' => ['title' => 'AKM-NEW']], $headers)
        ->assertCreated();
});

test('scopes do not narrow the master key', function (): void {
    $f = akmFixture();
    $headers = akmKey($f['app'], AppKeyType::MasterKey, ['records.read']);

    $this->getJson(akmUrl($f['app'], $f['collection'], $f['records']['user']), $headers)
        ->assertOk()
        ->assertJsonPath('data.data.title', 'AKM-USER');

    $this->postJson(akmUrl($f['app'], $f['collection']), ['data' => ['title' => 'AKM-NEW']], $headers)
        ->assertCreated();

    $this->patchJson(akmUrl($f['app'], $f['collection'], $f['records']['user']), ['data' => ['title' => 'AKM-EDITED']], $headers)
        ->assertOk();

    expect($f['records']['user']->fresh()->data['title'])->toBe('AKM-EDITED');
});
