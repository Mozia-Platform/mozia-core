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
use Modules\Records\app\Models\Record;

/**
 * F6 — record writes authorize before they validate.
 *
 * UpdateRecordRequest validated the body before RecordController::update asked whether
 * the caller may write the record, so an app user who may not got 422 for an invalid body
 * on an existing id and 404 on a missing one (SEC-ORACLE-01). The question is now asked
 * first: such a caller gets the same 404 for an existing and a missing id, whatever the
 * body. Callers who may write keep every 422 they had.
 *
 * Keys without records.update / records.delete -- every public key, and the read-only
 * secret key -- never reach the form request: AuthenticateAppUser refuses them with 403 at
 * its capability check. Their test needs #31 (authentication before route-model binding)
 * for a missing id to get that 403 too; see the section that covers them.
 */
function f6aSession(App $app, AppUser $appUser): array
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

function f6aUrl(App $app, Collection $collection, Record|int|null $record = null): string
{
    $base = "/api/apps/{$app->id}/collections/{$collection->id}/records";

    if ($record === null) {
        return $base;
    }

    return $base.'/'.($record instanceof Record ? $record->id : $record);
}

/**
 * An open collection with a schema, an owner-only record of Alice's, an outsider (Carol)
 * and an id that names no record.
 *
 * @param  array<string, bool>|null  $appUserPermissions
 * @return array{app: App, collection: Collection, alice: AppUser, carol: AppUser, record: Record, missing: int}
 */
function f6aFixture(?array $appUserPermissions = ['create' => true, 'read' => true, 'update' => true, 'delete' => true]): array
{
    $app = App::factory()->create();
    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'messages',
        'app_user_permissions' => $appUserPermissions,
        'public_key_permissions' => null,
        'schema' => ['fields' => [['name' => 'body', 'type' => 'string', 'required' => true]]],
    ]);
    $alice = AppUser::factory()->create(['app_id' => $app->id]);
    $carol = AppUser::factory()->create(['app_id' => $app->id]);

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'created_by' => $alice->id,
        'data' => ['body' => 'private'],
        'acl' => ['read' => ['app_users' => [$alice->id]], 'write' => ['app_users' => [$alice->id]]],
    ]);

    return [
        'app' => $app,
        'collection' => $collection,
        'alice' => $alice,
        'carol' => $carol,
        'record' => $record,
        'missing' => (int) Record::query()->max('id') + 1000,
    ];
}

/** Bodies the form request refuses, and one it accepts. */
dataset('f6a bodies', [
    'data is not an object' => [['data' => 1]],
    'data is null' => [['data' => null]],
    'acl is not an object' => [['acl' => 'everyone']],
    'acl id is not an integer' => [['acl' => ['read' => ['app_users' => ['x']]]]],
    'a valid body' => [['data' => ['body' => 'tampered']]],
]);

/*
|--------------------------------------------------------------------------
| An app user who may not write: one answer for existing and missing ids
|--------------------------------------------------------------------------
*/

test('an outsider gets the same 404 for an existing and a missing record, whatever the body', function (string $method, array $body): void {
    $f = f6aFixture();
    $headers = f6aSession($f['app'], $f['carol']);

    $existing = $this->json($method, f6aUrl($f['app'], $f['collection'], $f['record']), $body, $headers);
    $missing = $this->json($method, f6aUrl($f['app'], $f['collection'], $f['missing']), $body, $headers);

    $existing->assertNotFound();
    $missing->assertNotFound();
    expect($existing->json())->toBe($missing->json());

    expect($f['record']->fresh()->data)->toBe(['body' => 'private']);
})->with(['PUT', 'PATCH'])->with('f6a bodies');

test('an outsider gets the same 404 for an existing and a missing record on delete', function (): void {
    $f = f6aFixture();
    $headers = f6aSession($f['app'], $f['carol']);

    $existing = $this->deleteJson(f6aUrl($f['app'], $f['collection'], $f['record']), [], $headers)->assertNotFound();
    $missing = $this->deleteJson(f6aUrl($f['app'], $f['collection'], $f['missing']), [], $headers)->assertNotFound();

    expect($existing->json())->toBe($missing->json())
        ->and(Record::query()->whereKey($f['record']->id)->exists())->toBeTrue();
});

test('a reader who may not write gets 404 before the body is validated', function (string $method): void {
    $f = f6aFixture();
    $f['record']->update(['acl' => [
        'read' => ['app_users' => [$f['alice']->id, $f['carol']->id]],
        'write' => ['app_users' => [$f['alice']->id]],
    ]]);
    $headers = f6aSession($f['app'], $f['carol']);

    $existing = $this->json($method, f6aUrl($f['app'], $f['collection'], $f['record']), ['data' => 1], $headers);
    $missing = $this->json($method, f6aUrl($f['app'], $f['collection'], $f['missing']), ['data' => 1], $headers);

    $existing->assertNotFound();
    expect($existing->json())->toBe($missing->json());
})->with(['PUT', 'PATCH']);

test('the collection gate is asked before the body is validated', function (?array $permissions, string $method): void {
    $f = f6aFixture($permissions);
    $headers = f6aSession($f['app'], $f['alice']);

    // Alice owns the record; the collection does not let app users update it.
    $existing = $this->json($method, f6aUrl($f['app'], $f['collection'], $f['record']), ['data' => 1], $headers);
    $missing = $this->json($method, f6aUrl($f['app'], $f['collection'], $f['missing']), ['data' => 1], $headers);

    $existing->assertNotFound();
    expect($existing->json())->toBe($missing->json());
})->with([
    'server-only collection' => [null],
    'read and create only' => [['create' => true, 'read' => true]],
])->with(['PUT', 'PATCH']);

/*
|--------------------------------------------------------------------------
| Callers who may write keep their validation errors
|--------------------------------------------------------------------------
*/

test('the record owner still gets 422 for an invalid body', function (string $method): void {
    $f = f6aFixture();
    $headers = f6aSession($f['app'], $f['alice']);
    $url = f6aUrl($f['app'], $f['collection'], $f['record']);

    $this->json($method, $url, ['data' => 1], $headers)
        ->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors(['data']);

    $this->json($method, $url, ['acl' => ['read' => ['app_users' => ['x']]]], $headers)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['acl.read.app_users.0']);

    // Schema validation is still the record service's, after authorization.
    $this->json($method, $url, ['data' => ['body' => 5]], $headers)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['data.body']);

    $this->json($method, $url, ['data' => ['body' => 'edited']], $headers)->assertOk();
    expect($f['record']->fresh()->data['body'])->toBe('edited');
})->with(['PUT', 'PATCH']);

test('a collaborator who is not the owner still gets 403 for an ACL rewrite', function (): void {
    $f = f6aFixture();
    $f['record']->update(['acl' => [
        'read' => ['app_users' => [$f['alice']->id, $f['carol']->id]],
        'write' => ['app_users' => [$f['alice']->id, $f['carol']->id]],
    ]]);

    $this->putJson(f6aUrl($f['app'], $f['collection'], $f['record']), [
        'acl' => ['read' => ['app_users' => [$f['carol']->id]]],
    ], f6aSession($f['app'], $f['carol']))->assertForbidden();
});

test('server keys and the dashboard owner still get 422 for an invalid body', function (string $who): void {
    $f = f6aFixture();
    $owner = User::factory()->create();
    $f['app']->update(['owner_id' => $owner->id]);
    $f['app']->users()->attach($owner->id, ['role' => 'admin']);
    $url = f6aUrl($f['app'], $f['collection'], $f['record']);

    $request = match ($who) {
        'dashboard owner' => $this->actingAs($owner, 'sanctum'),
        default => $this->withHeaders([
            'X-Mozia-App-Key' => AppKey::factory()->ofType(AppKeyType::from($who))->create(['app_id' => $f['app']->id])->rawKey,
        ]),
    };

    $request->putJson($url, ['data' => 1])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['data']);
    $request->putJson($url, ['data' => ['body' => 5]])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['data.body']);
})->with([
    'dashboard owner' => ['dashboard owner'],
    'master key' => [AppKeyType::MasterKey->value],
    'rest api key' => [AppKeyType::RestApiKey->value],
]);

test('a dashboard member without records.update is refused before the body is validated', function (): void {
    $f = f6aFixture();
    $member = User::factory()->create();
    AppRole::query()->updateOrCreate(['app_id' => $f['app']->id, 'slug' => 'reader'], [
        'name' => 'Reader',
        'is_system' => false,
        'permissions' => [Permission::RecordsRead->value => true],
    ]);
    $f['app']->users()->attach($member->id, ['role' => 'reader']);

    // The dashboard keeps its 403 (unchanged); what changed is that the body no longer
    // decides between 403 and 422.
    $this->actingAs($member, 'sanctum')
        ->putJson(f6aUrl($f['app'], $f['collection'], $f['record']), ['data' => 1])
        ->assertForbidden();
});

/*
|--------------------------------------------------------------------------
| Keys without write capability: one 403 for existing and missing ids
|--------------------------------------------------------------------------
|
| No public key type (javascript_key, client_key, dotnet_key) holds records.update or
| records.delete, and neither does the read-only secret key (AppKeyCapabilityRegistry).
| AuthenticateAppUser refuses them at its capability check with 403 FORBIDDEN, "This API
| key only has read access." -- before the form request, the controller and, with #31
| (F5 M1: authentication before route-model binding), the {record} lookup. The answer
| depends on the key type, the route and the method, never on the id.
|
| DEPENDS ON #31. On a tree where SubstituteBindings still runs before mozia.app-auth, a
| missing id is a binding 404 while an existing one is the middleware 403, and the first
| test below fails on the missing id. That split is the existence oracle this test exists
| to catch, so it asserts 403 for both and does not accept 404.
|
| Headers: the capability refusal leaves no principal on the request, so
| ThrottleUnauthenticatedSdkRequests counts it in the client-address bucket and adds
| X-RateLimit-Limit / X-RateLimit-Remaining. Every id lands in that one bucket: the limit is
| the same, and Remaining drops by exactly one per request in request order, whatever the
| id. Remaining is the only field that legitimately differs between the responses.
*/

test('a key without write capability gets the same 403 for an existing record and a missing id', function (AppKeyType $type, string $method, array $body): void {
    $f = f6aFixture();
    $f['collection']->update(['public_key_permissions' => ['read' => true]]);

    // A record the key can read (no ACL, collection open to public reads) and Alice's
    // owner-only record, which it cannot; then an id past every row, trashed ones included.
    $readable = Record::factory()->create([
        'app_id' => $f['app']->id,
        'collection_id' => $f['collection']->id,
        'data' => ['body' => 'public'],
        'acl' => null,
    ]);
    $missingId = (int) Record::withTrashed()->max('id') + 1_000_000;
    expect(Record::withTrashed()->whereKey($missingId)->exists())->toBeFalse();

    $snapshot = fn (): array => Record::withTrashed()->orderBy('id')->get()
        ->map(fn (Record $record): array => $record->getRawOriginal())
        ->all();
    $before = $snapshot();

    $headers = ['X-Mozia-App-Key' => AppKey::factory()->ofType($type)->create(['app_id' => $f['app']->id])->rawKey];
    $responses = [];
    foreach (['readable' => $readable->id, 'unreadable' => $f['record']->id, 'missing' => $missingId] as $label => $id) {
        $responses[$label] = $this->json($method, f6aUrl($f['app'], $f['collection'], $id), $body, $headers);
    }

    $first = $responses['readable'];
    $first->assertHeader('X-RateLimit-Limit')->assertHeader('X-RateLimit-Remaining');
    $firstRemaining = (int) $first->headers->get('X-RateLimit-Remaining');

    $step = 0;
    foreach ($responses as $label => $response) {
        $response->assertForbidden()->assertExactJson([
            'success' => false,
            'message' => 'This API key only has read access.',
            'code' => 'FORBIDDEN',
        ]);
        expect($response->json())->toBe($first->json(), "{$label}: decoded body")
            ->and($response->getContent())->toBe($first->getContent(), "{$label}: raw body");

        $response->assertHeader('X-RateLimit-Limit', $first->headers->get('X-RateLimit-Limit'));
        expect((int) $response->headers->get('X-RateLimit-Remaining'))->toBe($firstRemaining - $step, "{$label}: same bucket");
        $step++;
    }

    // Nothing was written, created or deleted, soft deletes included.
    expect($snapshot())->toBe($before)
        ->and(Record::withTrashed()->count())->toBe(count($before))
        ->and(Record::query()->whereKey([$readable->id, $f['record']->id])->count())->toBe(2)
        ->and(Record::withTrashed()->whereKey($missingId)->exists())->toBeFalse();
})->with([
    'javascript key' => AppKeyType::JavascriptKey,
    'client key' => AppKeyType::ClientKey,
    'dotnet key' => AppKeyType::DotnetKey,
    'read-only secret key' => AppKeyType::Read,
])->with([
    'PUT, invalid body' => ['PUT', ['data' => 1]],
    'PUT, valid body' => ['PUT', ['data' => ['body' => 'tampered']]],
    'PATCH, invalid body' => ['PATCH', ['data' => 1]],
    'PATCH, valid body' => ['PATCH', ['data' => ['body' => 'tampered']]],
    'DELETE' => ['DELETE', []],
]);

test('a key with write capability still updates and deletes', function (AppKeyType $type): void {
    $f = f6aFixture();
    $record = Record::factory()->create([
        'app_id' => $f['app']->id,
        'collection_id' => $f['collection']->id,
        'data' => ['body' => 'original'],
        'acl' => null,
    ]);
    $headers = ['X-Mozia-App-Key' => AppKey::factory()->ofType($type)->create(['app_id' => $f['app']->id])->rawKey];
    $url = f6aUrl($f['app'], $f['collection'], $record);

    $this->putJson($url, ['data' => ['body' => 'put']], $headers)->assertOk();
    expect($record->fresh()->data['body'])->toBe('put');

    $this->patchJson($url, ['data' => ['body' => 'patched']], $headers)->assertOk();
    expect($record->fresh()->data['body'])->toBe('patched');

    $this->deleteJson($url, [], $headers)->assertOk()->assertJsonPath('success', true);
    expect(Record::query()->whereKey($record->id)->exists())->toBeFalse();
})->with([
    'master key' => AppKeyType::MasterKey,
    'rest api key' => AppKeyType::RestApiKey,
]);

/*
|--------------------------------------------------------------------------
| Create: the collection gate
|--------------------------------------------------------------------------
*/

test('an app user who may not create gets the same 404 for an existing and a missing collection, whatever the body', function (array $body): void {
    $f = f6aFixture(['read' => true]);
    $headers = f6aSession($f['app'], $f['carol']);
    $missingCollection = (int) Collection::query()->max('id') + 1000;

    $existing = $this->postJson(f6aUrl($f['app'], $f['collection']), $body, $headers);
    $missing = $this->postJson("/api/apps/{$f['app']->id}/collections/{$missingCollection}/records", $body, $headers);

    $existing->assertNotFound();
    expect($existing->json())->toBe($missing->json());
})->with([
    'no data' => [[]],
    'data is not an object' => [['data' => 1]],
    'a valid body' => [['data' => ['body' => 'x']]],
]);
