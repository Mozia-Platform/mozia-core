<?php

use App\Enums\AppKeyType;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/**
 * A3 — protected write responses.
 *
 * Write permission does not imply read permission. A write is authorized on its own terms
 * (a writer key by route capability, an app user by the collection gate and `acl.write`, a
 * dashboard member by RecordPolicy::update), and the create/update response used to be the
 * full RecordResource whatever the caller could read, so `PATCH {}` read any record the
 * caller could write.
 *
 * The contract pinned here:
 *
 * - The write itself succeeds exactly as before; only its response body changes.
 * - When the caller may GET the record the write produced, the body is exactly what that
 *   GET returns (same RecordResource, same N1 metadata, same field_access/N4 redaction).
 * - Otherwise the body is a receipt: id, app_id, collection_id, readable: false and the
 *   timestamps. No data, included, acl, created_by or is_owner.
 * - DELETE never carried record content and is unchanged.
 */
const PWR_SECRET = 'PWR-SECRET-SALARY';

const PWR_RECEIPT_KEYS = ['id', 'app_id', 'collection_id', 'readable', 'created_at', 'updated_at'];

dataset('pwr writer key types', [
    'rest_api_key' => [AppKeyType::RestApiKey],
    'write' => [AppKeyType::Write],
    'admin' => [AppKeyType::Admin],
]);

dataset('pwr public key types', [
    'client_key' => [AppKeyType::ClientKey],
    'javascript_key' => [AppKeyType::JavascriptKey],
    'dotnet_key' => [AppKeyType::DotnetKey],
]);

dataset('pwr update methods', ['PUT', 'PATCH']);

function pwrKey(App $app, AppKeyType $type, ?array $scopes = null): array
{
    return ['X-Mozia-App-Key' => AppKey::factory()->ofType($type)->create([
        'app_id' => $app->id,
        'scopes' => $scopes,
    ])->rawKey];
}

function pwrSession(App $app, AppUser $appUser): array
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

function pwrUrl(App $app, Collection $collection, ?Record $record = null): string
{
    $base = "/api/apps/{$app->id}/collections/{$collection->id}/records";

    return $record ? "{$base}/{$record->id}" : $base;
}

/**
 * One collection open to app users and to public-key reads, with:
 *
 * - private: owned by `owner`, read by the owner only, written by the owner and by
 *   `collaborator` -- a write grant with no read grant;
 * - shared:  owned by `owner`, read and written by both, `salary` hidden from the
 *   collaborator;
 * - public:  owned by `owner`, `read.public: true` (keys do not read it over REST);
 * - server:  written as a server key writes, no ACL and no owner.
 *
 * Every record carries PWR_SECRET, so a body that leaks a record leaks the marker.
 *
 * @return array{app: App, collection: Collection, owner: AppUser, collaborator: AppUser, records: array<string, Record>}
 */
function pwrFixture(): array
{
    $app = App::factory()->create();
    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'pwr_notes',
        'schema' => null,
        'app_user_permissions' => ['create' => true, 'read' => true, 'update' => true, 'delete' => true],
        'public_key_permissions' => ['read' => true],
    ]);
    $owner = AppUser::factory()->create(['app_id' => $app->id]);
    $collaborator = AppUser::factory()->create(['app_id' => $app->id]);

    $make = fn (string $title, ?int $createdBy, ?array $acl): Record => Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'created_by' => $createdBy,
        'data' => ['title' => $title, 'salary' => PWR_SECRET],
        'acl' => $acl,
    ]);

    return [
        'app' => $app,
        'collection' => $collection,
        'owner' => $owner,
        'collaborator' => $collaborator,
        'records' => [
            'private' => $make('PWR-PRIVATE', $owner->id, [
                'read' => ['app_users' => [$owner->id]],
                'write' => ['app_users' => [$owner->id, $collaborator->id]],
            ]),
            'shared' => $make('PWR-SHARED', $owner->id, [
                'read' => ['app_users' => [$owner->id, $collaborator->id]],
                'write' => ['app_users' => [$owner->id, $collaborator->id]],
                'field_access' => ['hidden_fields' => ['app_users' => [(string) $collaborator->id => ['salary']]]],
            ]),
            'public' => $make('PWR-PUBLIC', $owner->id, [
                'read' => ['public' => true],
                'write' => ['app_users' => [$owner->id]],
            ]),
            'server' => $make('PWR-SERVER', null, null),
        ],
    ];
}

/** The receipt: the write landed, and nothing a GET would refuse is in the body. */
function pwrAssertReceipt(TestResponse $response, int $recordId, App $app, Collection $collection): void
{
    $response->assertJsonPath('success', true)
        ->assertJsonPath('data.id', $recordId)
        ->assertJsonPath('data.app_id', $app->id)
        ->assertJsonPath('data.collection_id', $collection->id)
        ->assertJsonPath('data.readable', false)
        ->assertJsonMissingPath('data.data')
        ->assertJsonMissingPath('data.included')
        ->assertJsonMissingPath('data.acl')
        ->assertJsonMissingPath('data.created_by')
        ->assertJsonMissingPath('data.is_owner');

    expect(array_keys($response->json('data')))->toBe(PWR_RECEIPT_KEYS)
        ->and($response->json('data.created_at'))->toBeString()
        ->and($response->json('data.updated_at'))->toBeString()
        ->and((string) $response->getContent())->not->toContain(PWR_SECRET);
}

/** A readable record's write body is exactly what a GET by the same caller returns. */
function pwrAssertSameAsShow(TestResponse $write, string $showUrl, array $headers): TestResponse
{
    $show = test()->getJson($showUrl, $headers)->assertOk();

    expect($write->json('data'))->toEqual($show->json('data'))
        ->and($write->json('data'))->not->toHaveKey('readable');

    return $show;
}

/*
|--------------------------------------------------------------------------
| Writer keys: rest_api_key, write, admin
|--------------------------------------------------------------------------
*/

test('a writer key updating a record it cannot read gets a receipt, and the update lands', function (AppKeyType $type, string $method, string $kind): void {
    $f = pwrFixture();
    $record = $f['records'][$kind];
    $headers = pwrKey($f['app'], $type);
    $url = pwrUrl($f['app'], $f['collection'], $record);

    // The control: the same key cannot GET this record.
    $this->getJson($url, $headers)->assertNotFound();

    $response = $this->json($method, $url, ['data' => ['title' => 'PWR-EDITED']], $headers)->assertOk();

    pwrAssertReceipt($response, $record->id, $f['app'], $f['collection']);

    $fresh = $record->fresh();
    expect($fresh->data['title'])->toBe('PWR-EDITED')
        ->and($fresh->data['salary'])->toBe(PWR_SECRET)
        ->and($fresh->acl)->toBe($record->acl);
})->with('pwr writer key types')->with('pwr update methods')->with(['private', 'public']);

test('an empty PATCH by a writer key is no longer a read', function (AppKeyType $type): void {
    $f = pwrFixture();
    $record = $f['records']['private'];

    $response = $this->patchJson(pwrUrl($f['app'], $f['collection'], $record), [], pwrKey($f['app'], $type))
        ->assertOk();

    pwrAssertReceipt($response, $record->id, $f['app'], $f['collection']);
    expect($record->fresh()->data)->toBe($record->data);
})->with('pwr writer key types');

test('a writer key creating a record it cannot read gets a receipt, and the record is stored', function (AppKeyType $type): void {
    $f = pwrFixture();
    $acl = ['read' => ['app_users' => [$f['owner']->id]], 'write' => ['app_users' => [$f['owner']->id]]];

    $response = $this->postJson(pwrUrl($f['app'], $f['collection']), [
        'data' => ['title' => 'PWR-NEW', 'salary' => PWR_SECRET],
        'acl' => $acl,
    ], pwrKey($f['app'], $type))->assertCreated();

    $id = $response->json('data.id');
    pwrAssertReceipt($response, $id, $f['app'], $f['collection']);

    $created = Record::query()->findOrFail($id);
    expect($created->data)->toBe(['title' => 'PWR-NEW', 'salary' => PWR_SECRET])
        ->and($created->acl['read']['app_users'])->toBe([$f['owner']->id])
        ->and($created->acl['write']['app_users'])->toBe([$f['owner']->id])
        ->and($created->created_by)->toBeNull();
})->with('pwr writer key types');

test('a writer key gets exactly the GET body for a record it can read', function (AppKeyType $type, string $method): void {
    $f = pwrFixture();
    $record = $f['records']['server'];
    $headers = pwrKey($f['app'], $type);
    $url = pwrUrl($f['app'], $f['collection'], $record);

    $response = $this->json($method, $url, ['data' => ['title' => 'PWR-EDITED']], $headers)
        ->assertOk()
        ->assertJsonPath('data.data.title', 'PWR-EDITED')
        // N1 and field_access as on GET: a secret key sees the metadata and every field.
        ->assertJsonPath('data.data.salary', PWR_SECRET)
        ->assertJsonPath('data.acl', null)
        ->assertJsonPath('data.created_by', null);

    pwrAssertSameAsShow($response, $url, $headers);
})->with('pwr writer key types')->with('pwr update methods');

test('a writer key gets exactly the GET body for a record it creates without a read grant', function (AppKeyType $type): void {
    $f = pwrFixture();
    $headers = pwrKey($f['app'], $type);

    $response = $this->postJson(pwrUrl($f['app'], $f['collection']), ['data' => ['title' => 'PWR-NEW']], $headers)
        ->assertCreated()
        ->assertJsonPath('data.data.title', 'PWR-NEW')
        ->assertJsonPath('data.created_by', null);

    pwrAssertSameAsShow($response, pwrUrl($f['app'], $f['collection'], Record::query()->findOrFail($response->json('data.id'))), $headers);
})->with('pwr writer key types');

test('the answer follows the record the write produced: clearing the read grant returns the record', function (AppKeyType $type): void {
    $f = pwrFixture();
    $record = $f['records']['private'];
    $headers = pwrKey($f['app'], $type);
    $url = pwrUrl($f['app'], $f['collection'], $record);

    // A key may rewrite any ACL (documented, unchanged). Once the record has no read grant
    // the key reads it on GET, so the write response is the full record again.
    $response = $this->patchJson($url, ['acl' => ['write' => ['app_users' => [$f['owner']->id]]]], $headers)
        ->assertOk()
        ->assertJsonPath('data.data.title', 'PWR-PRIVATE');

    pwrAssertSameAsShow($response, $url, $headers);
})->with('pwr writer key types');

test('a writer key delete response carries no record, readable or not', function (AppKeyType $type, string $kind): void {
    $f = pwrFixture();
    $record = $f['records'][$kind];

    $response = $this->deleteJson(pwrUrl($f['app'], $f['collection'], $record), [], pwrKey($f['app'], $type))
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonMissingPath('data');

    expect((string) $response->getContent())->not->toContain(PWR_SECRET)
        ->and(Record::query()->whereKey($record->id)->exists())->toBeFalse();
})->with('pwr writer key types')->with(['private', 'server']);

/*
|--------------------------------------------------------------------------
| Per-key scopes: records.read is asked as GET asks it
|--------------------------------------------------------------------------
*/

test('a key scoped without records.read gets a receipt even for a record with no read grant', function (string $method): void {
    $f = pwrFixture();
    $record = $f['records']['server'];
    $headers = pwrKey($f['app'], AppKeyType::RestApiKey, ['records.update']);
    $url = pwrUrl($f['app'], $f['collection'], $record);

    $this->getJson($url, $headers)
        ->assertForbidden()
        ->assertJsonPath('message', 'This API key does not have the required scope: records.read.');

    $response = $this->json($method, $url, ['data' => ['title' => 'PWR-EDITED']], $headers)->assertOk();

    pwrAssertReceipt($response, $record->id, $f['app'], $f['collection']);
    expect($record->fresh()->data['title'])->toBe('PWR-EDITED');
})->with('pwr update methods');

test('a key scoped to records.create alone gets a receipt for what it creates', function (): void {
    $f = pwrFixture();

    $response = $this->postJson(pwrUrl($f['app'], $f['collection']), ['data' => ['title' => 'PWR-NEW']], pwrKey($f['app'], AppKeyType::RestApiKey, ['records.create']))
        ->assertCreated();

    pwrAssertReceipt($response, $response->json('data.id'), $f['app'], $f['collection']);
    expect(Record::query()->findOrFail($response->json('data.id'))->data)->toBe(['title' => 'PWR-NEW']);
});

test('a key scoped with records.read and records.update gets the full body where it reads', function (): void {
    $f = pwrFixture();
    $record = $f['records']['server'];
    $headers = pwrKey($f['app'], AppKeyType::Write, ['records.read', 'records.update']);
    $url = pwrUrl($f['app'], $f['collection'], $record);

    $response = $this->patchJson($url, ['data' => ['title' => 'PWR-EDITED']], $headers)
        ->assertOk()
        ->assertJsonPath('data.data.title', 'PWR-EDITED');

    pwrAssertSameAsShow($response, $url, $headers);
});

/*
|--------------------------------------------------------------------------
| Master key: unchanged, it reads everything
|--------------------------------------------------------------------------
*/

test('the master key still gets the full record on every write', function (string $kind, ?array $scopes): void {
    $f = pwrFixture();
    $record = $f['records'][$kind];
    $headers = pwrKey($f['app'], AppKeyType::MasterKey, $scopes);
    $url = pwrUrl($f['app'], $f['collection'], $record);

    $response = $this->patchJson($url, ['data' => ['title' => 'PWR-EDITED']], $headers)
        ->assertOk()
        ->assertJsonPath('data.data.title', 'PWR-EDITED')
        ->assertJsonPath('data.data.salary', PWR_SECRET)
        ->assertJsonPath('data.acl', $record->acl)
        ->assertJsonPath('data.created_by', $record->created_by);

    pwrAssertSameAsShow($response, $url, $headers);

    $created = $this->postJson(pwrUrl($f['app'], $f['collection']), [
        'data' => ['title' => 'PWR-NEW'],
        'acl' => ['read' => ['app_users' => [$f['owner']->id]]],
    ], $headers)->assertCreated()->assertJsonPath('data.data.title', 'PWR-NEW');

    expect($created->json('data'))->not->toHaveKey('readable');
})->with(['private', 'public', 'server'])->with([
    'unscoped' => [null],
    // The master key ignores scopes (AppKeyCapabilityRegistry), for reads as for writes.
    'scoped to records.update' => [['records.update']],
]);

/*
|--------------------------------------------------------------------------
| Public keys: no write at all, so nothing to redact (N4 stays on reads)
|--------------------------------------------------------------------------
*/

test('a public key still cannot write, so no write response exists to redact', function (AppKeyType $type, string $kind): void {
    $f = pwrFixture();
    $record = $f['records'][$kind];
    $headers = pwrKey($f['app'], $type);
    $before = Record::query()->count();

    $responses = [
        $this->postJson(pwrUrl($f['app'], $f['collection']), ['data' => ['title' => 'PWR-NEW']], $headers),
        $this->putJson(pwrUrl($f['app'], $f['collection'], $record), ['data' => ['title' => 'PWR-EDITED']], $headers),
        $this->patchJson(pwrUrl($f['app'], $f['collection'], $record), [], $headers),
        $this->deleteJson(pwrUrl($f['app'], $f['collection'], $record), [], $headers),
    ];

    foreach ($responses as $response) {
        $response->assertForbidden()
            ->assertJsonPath('message', 'This API key only has read access.')
            ->assertJsonMissingPath('data');
        expect((string) $response->getContent())->not->toContain(PWR_SECRET);
    }

    expect(Record::query()->count())->toBe($before)
        ->and($record->fresh()->data['title'])->toBe($record->data['title']);
})->with('pwr public key types')->with(['private', 'server']);

/*
|--------------------------------------------------------------------------
| App users
|--------------------------------------------------------------------------
*/

test('an app user granted write but not read gets a receipt, and the update lands', function (string $method): void {
    $f = pwrFixture();
    $record = $f['records']['private'];
    $headers = pwrSession($f['app'], $f['collaborator']);
    $url = pwrUrl($f['app'], $f['collection'], $record);

    $this->getJson($url, $headers)->assertNotFound();

    $response = $this->json($method, $url, ['data' => ['title' => 'PWR-EDITED']], $headers)->assertOk();

    pwrAssertReceipt($response, $record->id, $f['app'], $f['collection']);
    expect($record->fresh()->data)->toBe(['title' => 'PWR-EDITED', 'salary' => PWR_SECRET]);
})->with('pwr update methods');

test('an empty PATCH by an app user granted write but not read is no longer a read', function (): void {
    $f = pwrFixture();
    $record = $f['records']['private'];

    $response = $this->patchJson(pwrUrl($f['app'], $f['collection'], $record), [], pwrSession($f['app'], $f['collaborator']))
        ->assertOk();

    pwrAssertReceipt($response, $record->id, $f['app'], $f['collection']);
    expect($record->fresh()->data)->toBe($record->data);
});

test('an app user who reads the record gets exactly the GET body, hidden fields still withheld', function (string $method): void {
    $f = pwrFixture();
    $record = $f['records']['shared'];
    $headers = pwrSession($f['app'], $f['collaborator']);
    $url = pwrUrl($f['app'], $f['collection'], $record);

    $response = $this->json($method, $url, ['data' => ['title' => 'PWR-EDITED']], $headers)
        ->assertOk()
        ->assertJsonPath('data.data.title', 'PWR-EDITED')
        ->assertJsonMissingPath('data.data.salary')
        ->assertJsonMissingPath('data.acl')
        ->assertJsonMissingPath('data.created_by')
        ->assertJsonPath('data.is_owner', false);

    expect((string) $response->getContent())->not->toContain(PWR_SECRET);
    pwrAssertSameAsShow($response, $url, $headers);

    // The hidden field was redacted from the response, not dropped from the record.
    expect($record->fresh()->data['salary'])->toBe(PWR_SECRET);
})->with('pwr update methods');

test('the record owner gets exactly the GET body on create and update', function (): void {
    $f = pwrFixture();
    $headers = pwrSession($f['app'], $f['owner']);
    $record = $f['records']['private'];
    $url = pwrUrl($f['app'], $f['collection'], $record);

    $update = $this->patchJson($url, ['data' => ['title' => 'PWR-EDITED']], $headers)
        ->assertOk()
        ->assertJsonPath('data.data.salary', PWR_SECRET)
        ->assertJsonPath('data.is_owner', true)
        ->assertJsonPath('data.created_by', $f['owner']->id)
        ->assertJsonPath('data.acl.write.app_users', [$f['owner']->id, $f['collaborator']->id]);

    pwrAssertSameAsShow($update, $url, $headers);

    $create = $this->postJson(pwrUrl($f['app'], $f['collection']), ['data' => ['title' => 'PWR-NEW']], $headers)
        ->assertCreated()
        ->assertJsonPath('data.data.title', 'PWR-NEW')
        ->assertJsonPath('data.is_owner', true)
        ->assertJsonPath('data.acl.read.app_users', [$f['owner']->id]);

    pwrAssertSameAsShow($create, pwrUrl($f['app'], $f['collection'], Record::query()->findOrFail($create->json('data.id'))), $headers);
});

test('an app user writing to a collection they may not read gets a receipt', function (): void {
    $app = App::factory()->create();
    $user = AppUser::factory()->create(['app_id' => $app->id]);
    $headers = pwrSession($app, $user);

    // A write-only inbox: app users may create, and update their own entries, but not read.
    $inbox = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'pwr_inbox',
        'schema' => null,
        'app_user_permissions' => ['create' => true, 'update' => true],
    ]);

    $create = $this->postJson(pwrUrl($app, $inbox), ['data' => ['title' => 'PWR-NEW', 'salary' => PWR_SECRET]], $headers)
        ->assertCreated();

    $id = $create->json('data.id');
    pwrAssertReceipt($create, $id, $app, $inbox);

    $record = Record::query()->findOrFail($id);
    expect($record->created_by)->toBe($user->id)
        ->and($record->data)->toBe(['title' => 'PWR-NEW', 'salary' => PWR_SECRET]);

    $this->getJson(pwrUrl($app, $inbox, $record), $headers)->assertNotFound();

    $update = $this->patchJson(pwrUrl($app, $inbox, $record), ['data' => ['title' => 'PWR-EDITED']], $headers)
        ->assertOk();

    pwrAssertReceipt($update, $id, $app, $inbox);
    expect($record->fresh()->data['title'])->toBe('PWR-EDITED');
});

test('an app user still cannot write a record they hold no write grant on', function (): void {
    $f = pwrFixture();
    $stranger = AppUser::factory()->create(['app_id' => $f['app']->id]);
    $record = $f['records']['private'];

    $this->patchJson(pwrUrl($f['app'], $f['collection'], $record), [], pwrSession($f['app'], $stranger))
        ->assertNotFound()
        ->assertJsonMissingPath('data');
});

/*
|--------------------------------------------------------------------------
| Dashboard members on the API
|--------------------------------------------------------------------------
*/

test('a dashboard member who may write but not read the record gets a receipt', function (): void {
    $owner = User::factory()->create();
    $reader = User::factory()->create();
    $editor = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($reader->id, ['role' => 'editor']);
    $app->users()->attach($editor->id, ['role' => 'editor']);
    $collection = Collection::factory()->create(['app_id' => $app->id, 'schema' => null]);

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'PWR-DASH', 'salary' => PWR_SECRET],
        'acl' => [
            'read' => ['dashboard_users' => [$reader->id]],
            'write' => ['dashboard_users' => [$reader->id, $editor->id]],
        ],
    ]);
    $url = pwrUrl($app, $collection, $record);

    $this->actingAs($editor, 'sanctum')->getJson($url)->assertForbidden();

    $response = $this->actingAs($editor, 'sanctum')
        ->putJson($url, ['data' => ['title' => 'PWR-EDITED']])
        ->assertOk();

    pwrAssertReceipt($response, $record->id, $app, $collection);
    expect($record->fresh()->data)->toBe(['title' => 'PWR-EDITED', 'salary' => PWR_SECRET]);
});

test('the app owner and a reading member get exactly the GET body', function (string $who): void {
    $owner = User::factory()->create();
    $reader = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);
    $app->users()->attach($reader->id, ['role' => 'editor']);
    $collection = Collection::factory()->create(['app_id' => $app->id, 'schema' => null]);

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'PWR-DASH'],
        'acl' => [
            'read' => ['dashboard_users' => [$reader->id]],
            'write' => ['dashboard_users' => [$reader->id]],
        ],
    ]);
    $url = pwrUrl($app, $collection, $record);
    $user = $who === 'owner' ? $owner : $reader;

    $response = $this->actingAs($user, 'sanctum')
        ->patchJson($url, ['data' => ['title' => 'PWR-EDITED']])
        ->assertOk()
        ->assertJsonPath('data.data.title', 'PWR-EDITED');

    $show = $this->actingAs($user, 'sanctum')->getJson($url)->assertOk();
    expect($response->json('data'))->toEqual($show->json('data'))
        ->and($response->json('data'))->not->toHaveKey('readable');
})->with(['owner', 'reading member']);

/*
|--------------------------------------------------------------------------
| App isolation is unchanged
|--------------------------------------------------------------------------
*/

test('a writer key of another app is refused before any write or response body', function (AppKeyType $type): void {
    $f = pwrFixture();
    $other = App::factory()->create();
    $record = $f['records']['server'];

    $this->patchJson(pwrUrl($f['app'], $f['collection'], $record), ['data' => ['title' => 'PWR-FOREIGN']], pwrKey($other, $type))
        ->assertForbidden()
        ->assertJsonPath('message', 'API key does not belong to this application.')
        ->assertJsonMissingPath('data');

    expect($record->fresh()->data['title'])->toBe('PWR-SERVER');
})->with('pwr writer key types');
