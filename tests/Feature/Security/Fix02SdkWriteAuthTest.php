<?php

use App\Enums\AppKeyType;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/**
 * FIX-02 — SDK write authentication.
 *
 * Writes are authorized by a verified app-user session, never by a public app key, and
 * never by a secret key shipped to a client. Every assertion here is about the server:
 * an SDK that gets the headers wrong must be rejected regardless of what it intended.
 */
function fix02Session(App $app, AppUser $appUser, ?string $expiresAt = null): array
{
    $rawToken = 'mz_session_'.bin2hex(random_bytes(32));

    AppSession::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
        'token_hash' => AppSession::hashToken($rawToken),
        'expires_at' => $expiresAt ?? now()->addDay(),
    ]);

    return ['X-Mozia-Session-Token' => $rawToken];
}

/**
 * The collection is opted in to app-user access (FIX-02B). Collections are
 * server-only by default; these tests are about what the record ACL does once an
 * app user is through that gate. The gate itself is covered by
 * Fix02bCollectionAuthorizationTest.
 */
function fix02Fixture(): array
{
    $app = App::factory()->create();

    return [
        'app' => $app,
        'collection' => Collection::factory()->create([
            'app_id' => $app->id,
            'app_user_permissions' => [
                'create' => true, 'read' => true, 'update' => true, 'delete' => true,
            ],
        ]),
        'user' => AppUser::factory()->create(['app_id' => $app->id]),
    ];
}

function fix02RecordsUrl(App $app, Collection $collection, ?Record $record = null): string
{
    $base = "/api/apps/{$app->id}/collections/{$collection->id}/records";

    return $record ? "{$base}/{$record->id}" : $base;
}

/*
|--------------------------------------------------------------------------
| A public app key alone never authorizes a write
|--------------------------------------------------------------------------
*/

dataset('public key types', [
    'javascript key' => AppKeyType::JavascriptKey,
    'client key' => AppKeyType::ClientKey,
    'dotnet key' => AppKeyType::DotnetKey,
]);

test('a public app key cannot create a record', function (AppKeyType $type): void {
    ['app' => $app, 'collection' => $collection] = fix02Fixture();
    $key = AppKey::factory()->ofType($type)->create(['app_id' => $app->id]);

    $this->postJson(fix02RecordsUrl($app, $collection), ['data' => ['title' => 'x']], [
        'X-Mozia-App-Key' => $key->rawKey,
    ])->assertForbidden();

    expect(Record::query()->count())->toBe(0);
})->with('public key types');

test('a public app key cannot update a record', function (AppKeyType $type): void {
    ['app' => $app, 'collection' => $collection] = fix02Fixture();
    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'original'],
    ]);
    $key = AppKey::factory()->ofType($type)->create(['app_id' => $app->id]);

    $this->putJson(fix02RecordsUrl($app, $collection, $record), ['data' => ['title' => 'tampered']], [
        'X-Mozia-App-Key' => $key->rawKey,
    ])->assertNotFound(); // F6 (deliberate contract change): a public key refused a write on a record it cannot read gets 404, closing the 403-vs-404 existence oracle.

    expect($record->fresh()->data['title'])->toBe('original');
})->with('public key types');

test('a public app key cannot delete a record', function (AppKeyType $type): void {
    ['app' => $app, 'collection' => $collection] = fix02Fixture();
    $record = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $collection->id]);
    $key = AppKey::factory()->ofType($type)->create(['app_id' => $app->id]);

    $this->deleteJson(fix02RecordsUrl($app, $collection, $record), [], [
        'X-Mozia-App-Key' => $key->rawKey,
    ])->assertNotFound(); // F6 (deliberate contract change): a public key refused a write on a record it cannot read gets 404, closing the 403-vs-404 existence oracle.

    expect(Record::query()->whereKey($record->id)->exists())->toBeTrue();
})->with('public key types');

test('a public app key cannot upload a file', function (AppKeyType $type): void {
    Storage::fake('local');
    ['app' => $app] = fix02Fixture();
    $key = AppKey::factory()->ofType($type)->create(['app_id' => $app->id]);

    $this->postJson("/api/apps/{$app->id}/files", [
        'file' => UploadedFile::fake()->create('x.txt', 1, 'text/plain'),
    ], ['X-Mozia-App-Key' => $key->rawKey])->assertForbidden();
})->with('public key types');

test('a public app key presented alongside a session token does not widen the session', function (): void {
    ['app' => $app, 'collection' => $collection, 'user' => $owner] = fix02Fixture();
    $other = AppUser::factory()->create(['app_id' => $app->id]);
    $foreign = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'created_by' => $other->id,
    ]);
    $key = AppKey::factory()->ofType(AppKeyType::JavascriptKey)->create(['app_id' => $app->id]);

    $headers = fix02Session($app, $owner) + ['X-Mozia-App-Key' => $key->rawKey];

    $this->putJson(fix02RecordsUrl($app, $collection, $foreign), ['data' => ['title' => 'x']], $headers)
        ->assertNotFound();
});

/*
|--------------------------------------------------------------------------
| A verified app-user session authorizes the user's own writes
|--------------------------------------------------------------------------
*/

test('an app user can create a record with a session token', function (): void {
    ['app' => $app, 'collection' => $collection, 'user' => $user] = fix02Fixture();

    $response = $this->postJson(
        fix02RecordsUrl($app, $collection),
        ['data' => ['title' => 'mine']],
        fix02Session($app, $user),
    )->assertCreated();

    $record = Record::query()->findOrFail($response->json('data.id'));

    expect($record->created_by)->toBe($user->id)
        ->and($record->data['title'])->toBe('mine');
});

test('a record created by an app user defaults to an owner-scoped ACL', function (): void {
    ['app' => $app, 'collection' => $collection, 'user' => $user] = fix02Fixture();

    $response = $this->postJson(
        fix02RecordsUrl($app, $collection),
        ['data' => ['title' => 'private']],
        fix02Session($app, $user),
    )->assertCreated();

    $record = Record::query()->findOrFail($response->json('data.id'));

    expect($record->acl)->toBe([
        'read' => ['app_users' => [$user->id]],
        'write' => ['app_users' => [$user->id]],
    ]);
});

test('an app user can read, update and delete their own record', function (): void {
    ['app' => $app, 'collection' => $collection, 'user' => $user] = fix02Fixture();
    $headers = fix02Session($app, $user);

    $id = $this->postJson(fix02RecordsUrl($app, $collection), ['data' => ['title' => 'v1']], $headers)
        ->assertCreated()->json('data.id');
    $record = Record::query()->findOrFail($id);

    $this->getJson(fix02RecordsUrl($app, $collection, $record), $headers)->assertOk();

    $this->putJson(fix02RecordsUrl($app, $collection, $record), ['data' => ['title' => 'v2']], $headers)
        ->assertOk();
    expect($record->fresh()->data['title'])->toBe('v2');

    $this->deleteJson(fix02RecordsUrl($app, $collection, $record), [], $headers)->assertOk();
    expect(Record::query()->whereKey($record->id)->exists())->toBeFalse();
});

test('an app user can list records with a session token', function (): void {
    ['app' => $app, 'collection' => $collection, 'user' => $user] = fix02Fixture();
    $headers = fix02Session($app, $user);

    $this->postJson(fix02RecordsUrl($app, $collection), ['data' => ['title' => 'mine']], $headers)
        ->assertCreated();

    $this->getJson(fix02RecordsUrl($app, $collection), $headers)
        ->assertOk()
        ->assertJsonCount(1, 'data');
});

/*
|--------------------------------------------------------------------------
| Isolation between app users and between apps
|--------------------------------------------------------------------------
*/

test('an app user cannot update another app users record', function (): void {
    ['app' => $app, 'collection' => $collection, 'user' => $owner] = fix02Fixture();
    $attacker = AppUser::factory()->create(['app_id' => $app->id]);

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'created_by' => $owner->id,
        'data' => ['title' => 'owned'],
    ]);

    // 404, not 403: a 403 would confirm an id the listing route refuses to confirm.
    $this->putJson(
        fix02RecordsUrl($app, $collection, $record),
        ['data' => ['title' => 'stolen']],
        fix02Session($app, $attacker),
    )->assertNotFound();

    expect($record->fresh()->data['title'])->toBe('owned');
});

test('an app user cannot delete another app users record', function (): void {
    ['app' => $app, 'collection' => $collection, 'user' => $owner] = fix02Fixture();
    $attacker = AppUser::factory()->create(['app_id' => $app->id]);
    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'created_by' => $owner->id,
    ]);

    $this->deleteJson(fix02RecordsUrl($app, $collection, $record), [], fix02Session($app, $attacker))
        ->assertNotFound();

    expect(Record::query()->whereKey($record->id)->exists())->toBeTrue();
});

test('an app user cannot read another app users owner-scoped record', function (): void {
    ['app' => $app, 'collection' => $collection, 'user' => $owner] = fix02Fixture();
    $attacker = AppUser::factory()->create(['app_id' => $app->id]);

    $id = $this->postJson(
        fix02RecordsUrl($app, $collection),
        ['data' => ['title' => 'secret value']],
        fix02Session($app, $owner),
    )->assertCreated()->json('data.id');
    $record = Record::query()->findOrFail($id);

    $attackerHeaders = fix02Session($app, $attacker);

    $this->getJson(fix02RecordsUrl($app, $collection, $record), $attackerHeaders)->assertNotFound();

    $this->getJson(fix02RecordsUrl($app, $collection), $attackerHeaders)
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

test('a session token from one app cannot write to another app', function (): void {
    ['app' => $appA, 'user' => $userA] = fix02Fixture();
    ['app' => $appB, 'collection' => $collectionB] = fix02Fixture();

    $this->postJson(
        fix02RecordsUrl($appB, $collectionB),
        ['data' => ['title' => 'cross tenant']],
        fix02Session($appA, $userA),
    )->assertUnauthorized();

    expect(Record::query()->count())->toBe(0);
});

/*
|--------------------------------------------------------------------------
| Session expiration and revocation
|--------------------------------------------------------------------------
*/

test('an expired session cannot write', function (): void {
    ['app' => $app, 'collection' => $collection, 'user' => $user] = fix02Fixture();
    $headers = fix02Session($app, $user, now()->subMinute()->toDateTimeString());

    $this->postJson(fix02RecordsUrl($app, $collection), ['data' => ['title' => 'x']], $headers)
        ->assertUnauthorized();

    expect(Record::query()->count())->toBe(0);
});

test('a revoked session cannot write', function (): void {
    ['app' => $app, 'collection' => $collection, 'user' => $user] = fix02Fixture();
    $headers = fix02Session($app, $user);

    $this->postJson(fix02RecordsUrl($app, $collection), ['data' => ['title' => 'before']], $headers)
        ->assertCreated();

    AppSession::query()->where('app_user_id', $user->id)->delete();

    $this->postJson(fix02RecordsUrl($app, $collection), ['data' => ['title' => 'after']], $headers)
        ->assertUnauthorized();

    expect(Record::query()->count())->toBe(1);
});

/*
|--------------------------------------------------------------------------
| ACL is server-enforced, and only the owner may rewrite it
|--------------------------------------------------------------------------
*/

test('a collaborator granted acl write access can update but not rewrite the acl', function (): void {
    ['app' => $app, 'collection' => $collection, 'user' => $owner] = fix02Fixture();
    $collaborator = AppUser::factory()->create(['app_id' => $app->id]);

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'created_by' => $owner->id,
        'data' => ['title' => 'shared'],
        'acl' => [
            'read' => ['app_users' => [$owner->id, $collaborator->id]],
            'write' => ['app_users' => [$owner->id, $collaborator->id]],
        ],
    ]);

    $headers = fix02Session($app, $collaborator);

    $this->putJson(fix02RecordsUrl($app, $collection, $record), ['data' => ['title' => 'edited']], $headers)
        ->assertOk();
    expect($record->fresh()->data['title'])->toBe('edited');

    $this->putJson(fix02RecordsUrl($app, $collection, $record), [
        'acl' => ['read' => ['app_users' => [$collaborator->id]], 'write' => ['app_users' => [$collaborator->id]]],
    ], $headers)->assertForbidden();

    expect($record->fresh()->acl['write']['app_users'])->toContain($owner->id);
});

test('the record owner can rewrite the acl', function (): void {
    ['app' => $app, 'collection' => $collection, 'user' => $owner] = fix02Fixture();
    $headers = fix02Session($app, $owner);

    $id = $this->postJson(fix02RecordsUrl($app, $collection), ['data' => ['title' => 'x']], $headers)
        ->assertCreated()->json('data.id');
    $record = Record::query()->findOrFail($id);

    $this->putJson(fix02RecordsUrl($app, $collection, $record), [
        'acl' => ['read' => ['public' => true], 'write' => ['app_users' => [$owner->id]]],
    ], $headers)->assertOk();

    expect($record->fresh()->acl['read']['public'])->toBeTrue();
});

test('an explicit acl supplied on create is honoured instead of the owner default', function (): void {
    ['app' => $app, 'collection' => $collection, 'user' => $owner] = fix02Fixture();
    $reader = AppUser::factory()->create(['app_id' => $app->id]);

    $id = $this->postJson(fix02RecordsUrl($app, $collection), [
        'data' => ['title' => 'announcement'],
        'acl' => ['read' => ['public' => true]],
    ], fix02Session($app, $owner))->assertCreated()->json('data.id');

    $record = Record::query()->findOrFail($id);

    $this->getJson(fix02RecordsUrl($app, $collection, $record), fix02Session($app, $reader))
        ->assertOk();
});

test('readonly fields are stripped from an app user update', function (): void {
    ['app' => $app, 'collection' => $collection, 'user' => $owner] = fix02Fixture();
    $collaborator = AppUser::factory()->create(['app_id' => $app->id]);

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'created_by' => $owner->id,
        'data' => ['title' => 'post', 'status' => 'approved'],
        'acl' => [
            'read' => ['app_users' => [$owner->id, $collaborator->id]],
            'write' => ['app_users' => [$owner->id, $collaborator->id]],
            'field_access' => [
                'readonly_fields' => ['app_users' => [(string) $collaborator->id => ['status']]],
            ],
        ],
    ]);

    $this->putJson(fix02RecordsUrl($app, $collection, $record), [
        'data' => ['title' => 'edited', 'status' => 'escalated'],
    ], fix02Session($app, $collaborator))->assertOk();

    $fresh = $record->fresh();

    expect($fresh->data['title'])->toBe('edited')
        ->and($fresh->data['status'])->toBe('approved');
});

/*
|--------------------------------------------------------------------------
| Server-side secret keys keep working
|--------------------------------------------------------------------------
*/

test('a secret REST API key can still create a record server-side', function (): void {
    ['app' => $app, 'collection' => $collection] = fix02Fixture();
    $key = AppKey::factory()->ofType(AppKeyType::RestApiKey)->create(['app_id' => $app->id]);

    $this->postJson(fix02RecordsUrl($app, $collection), ['data' => ['title' => 'server']], [
        'X-Mozia-App-Key' => $key->rawKey,
    ])->assertCreated();

    expect(Record::query()->count())->toBe(1);
});

test('a server-side key write records no app-user owner', function (): void {
    ['app' => $app, 'collection' => $collection] = fix02Fixture();
    $key = AppKey::factory()->ofType(AppKeyType::RestApiKey)->create(['app_id' => $app->id]);

    $id = $this->postJson(fix02RecordsUrl($app, $collection), ['data' => ['title' => 'server']], [
        'X-Mozia-App-Key' => $key->rawKey,
    ])->assertCreated()->json('data.id');

    expect(Record::query()->findOrFail($id)->created_by)->toBeNull();
});

test('a master key retains full record access', function (): void {
    ['app' => $app, 'collection' => $collection, 'user' => $owner] = fix02Fixture();
    $master = AppKey::factory()->ofType(AppKeyType::MasterKey)->create(['app_id' => $app->id]);

    $id = $this->postJson(fix02RecordsUrl($app, $collection), ['data' => ['title' => 'x']], fix02Session($app, $owner))
        ->assertCreated()->json('data.id');
    $record = Record::query()->findOrFail($id);

    $this->putJson(fix02RecordsUrl($app, $collection, $record), ['data' => ['title' => 'admin edit']], [
        'X-Mozia-App-Key' => $master->rawKey,
    ])->assertOk();

    expect($record->fresh()->data['title'])->toBe('admin edit');
});

test('the record owner is exposed so a client can tell whether it may change the acl', function (): void {
    ['app' => $app, 'collection' => $collection, 'user' => $owner] = fix02Fixture();

    $this->postJson(fix02RecordsUrl($app, $collection), ['data' => ['title' => 'x']], fix02Session($app, $owner))
        ->assertCreated()
        ->assertJsonPath('data.is_owner', true)
        ->assertJsonPath('data.created_by', $owner->id);
});

test('a record written by a server-side key reports no owner', function (): void {
    ['app' => $app, 'collection' => $collection] = fix02Fixture();
    $key = AppKey::factory()->ofType(AppKeyType::RestApiKey)->create(['app_id' => $app->id]);

    $this->postJson(fix02RecordsUrl($app, $collection), ['data' => ['title' => 'x']], [
        'X-Mozia-App-Key' => $key->rawKey,
    ])->assertCreated()->assertJsonPath('data.created_by', null);
});

/*
|--------------------------------------------------------------------------
| A key principal cannot read past the record ACL on the single-record route
|--------------------------------------------------------------------------
*/

test('a public app key cannot read an owner-scoped record by id', function (AppKeyType $type): void {
    ['app' => $app, 'collection' => $collection, 'user' => $owner] = fix02Fixture();

    $id = $this->postJson(fix02RecordsUrl($app, $collection), ['data' => ['title' => 'private']], fix02Session($app, $owner))
        ->assertCreated()->json('data.id');
    $record = Record::query()->findOrFail($id);

    $key = AppKey::factory()->ofType($type)->create(['app_id' => $app->id]);

    // Gate::before authorizes a key by route capability alone. Without the ACL gate this
    // returned 200 with the full record, while the listing route hid the same record.
    $this->getJson(fix02RecordsUrl($app, $collection, $record), ['X-Mozia-App-Key' => $key->rawKey])
        ->assertNotFound();

    // Since FIX-02B.1 the listing is 404 too: the fixture collection is opted in for
    // app-user sessions, not for public keys, and those are separate grants.
    $this->getJson(fix02RecordsUrl($app, $collection), ['X-Mozia-App-Key' => $key->rawKey])
        ->assertNotFound();
})->with('public key types');

test('a secret key cannot read an acl-restricted record by id either', function (): void {
    ['app' => $app, 'collection' => $collection, 'user' => $owner] = fix02Fixture();
    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'created_by' => $owner->id,
        'acl' => ['read' => ['app_users' => [$owner->id]]],
    ]);
    $key = AppKey::factory()->ofType(AppKeyType::RestApiKey)->create(['app_id' => $app->id]);

    $this->getJson(fix02RecordsUrl($app, $collection, $record), ['X-Mozia-App-Key' => $key->rawKey])
        ->assertNotFound();
});

test('a key still reads records that carry no read acl, and a master key reads everything', function (): void {
    ['app' => $app, 'collection' => $collection, 'user' => $owner] = fix02Fixture();
    $open = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $collection->id, 'acl' => null]);
    $closed = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'created_by' => $owner->id,
        'acl' => ['read' => ['app_users' => [$owner->id]]],
    ]);

    $key = AppKey::factory()->ofType(AppKeyType::RestApiKey)->create(['app_id' => $app->id]);
    $master = AppKey::factory()->ofType(AppKeyType::MasterKey)->create(['app_id' => $app->id]);

    $this->getJson(fix02RecordsUrl($app, $collection, $open), ['X-Mozia-App-Key' => $key->rawKey])
        ->assertOk();
    $this->getJson(fix02RecordsUrl($app, $collection, $closed), ['X-Mozia-App-Key' => $master->rawKey])
        ->assertOk();
});

/*
|--------------------------------------------------------------------------
| The response does not hand one app user another's identifiers
|--------------------------------------------------------------------------
*/

test('a reader of a shared record learns neither the owner id nor the acl', function (): void {
    ['app' => $app, 'collection' => $collection, 'user' => $owner] = fix02Fixture();
    $reader = AppUser::factory()->create(['app_id' => $app->id]);

    $id = $this->postJson(fix02RecordsUrl($app, $collection), [
        'data' => ['title' => 'shared'],
        'acl' => ['read' => ['public' => true], 'write' => ['app_users' => [$owner->id]]],
    ], fix02Session($app, $owner))->assertCreated()->json('data.id');
    $record = Record::query()->findOrFail($id);

    $this->getJson(fix02RecordsUrl($app, $collection, $record), fix02Session($app, $reader))
        ->assertOk()
        ->assertJsonMissingPath('data.acl')
        ->assertJsonMissingPath('data.created_by')
        ->assertJsonPath('data.is_owner', false);
});

test('the owner still sees the acl and is told they own the record', function (): void {
    ['app' => $app, 'collection' => $collection, 'user' => $owner] = fix02Fixture();
    $headers = fix02Session($app, $owner);

    $id = $this->postJson(fix02RecordsUrl($app, $collection), ['data' => ['title' => 'x']], $headers)
        ->assertCreated()
        ->assertJsonPath('data.is_owner', true)
        ->json('data.id');
    $record = Record::query()->findOrFail($id);

    $this->getJson(fix02RecordsUrl($app, $collection, $record), $headers)
        ->assertOk()
        ->assertJsonPath('data.is_owner', true)
        ->assertJsonPath('data.created_by', $owner->id)
        ->assertJsonPath('data.acl.write.app_users', [$owner->id]);
});

/*
|--------------------------------------------------------------------------
| ACL ids are typed, so a grant cannot be silently void
|--------------------------------------------------------------------------
*/

test('a numeric string acl id is normalised to an integer and actually grants', function (): void {
    ['app' => $app, 'collection' => $collection, 'user' => $owner] = fix02Fixture();
    $collaborator = AppUser::factory()->create(['app_id' => $app->id]);

    $id = $this->postJson(fix02RecordsUrl($app, $collection), [
        'data' => ['title' => 'shared'],
        'acl' => [
            'read' => ['app_users' => [(string) $owner->id, (string) $collaborator->id]],
            'write' => ['app_users' => [(string) $owner->id, (string) $collaborator->id]],
        ],
    ], fix02Session($app, $owner))->assertCreated()->json('data.id');

    $record = Record::query()->findOrFail($id);

    expect($record->acl['write']['app_users'])->toBe([$owner->id, $collaborator->id]);

    $this->putJson(fix02RecordsUrl($app, $collection, $record), ['data' => ['title' => 'edited']], fix02Session($app, $collaborator))
        ->assertOk();
});

test('a non-integer acl id is rejected rather than stored', function (): void {
    ['app' => $app, 'collection' => $collection, 'user' => $owner] = fix02Fixture();

    $this->postJson(fix02RecordsUrl($app, $collection), [
        'data' => ['title' => 'x'],
        'acl' => ['read' => ['app_users' => [true]]],
    ], fix02Session($app, $owner))->assertStatus(422);

    expect(Record::query()->count())->toBe(0);
});

test('the update path accepts the same acl shape the create path does', function (): void {
    ['app' => $app, 'collection' => $collection, 'user' => $owner] = fix02Fixture();
    $headers = fix02Session($app, $owner);

    $id = $this->postJson(fix02RecordsUrl($app, $collection), ['data' => ['title' => 'x']], $headers)
        ->assertCreated()->json('data.id');
    $record = Record::query()->findOrFail($id);

    $this->putJson(fix02RecordsUrl($app, $collection, $record), [
        'acl' => [
            'read' => ['public' => true],
            'write' => ['app_users' => [$owner->id]],
            'field_access' => ['readonly_fields' => ['app_users' => ['99' => ['status']]]],
        ],
    ], $headers)->assertOk();

    $fresh = $record->fresh();

    expect($fresh->acl['read']['public'])->toBeTrue()
        ->and($fresh->acl['field_access']['readonly_fields']['app_users']['99'])->toBe(['status']);
});
