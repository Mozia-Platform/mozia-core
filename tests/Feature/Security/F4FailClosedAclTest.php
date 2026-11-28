<?php

use App\Enums\AppKeyType;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/**
 * F4 — fail-closed record ACLs for app-user writes.
 *
 * Record::canPrincipalRead() reads an ACL with no usable `read` grant -- no `read` key,
 * or `read: null` -- as public. That meaning is kept for stored rows and for key and
 * dashboard writers. What changes is what an app user can write: a create that names no
 * reader becomes owner-only, an update that would name no reader is refused with 422,
 * a `read` map that is present but grants nobody (empty lists, `public: false`) is
 * stored as `read.app_users: [creator]` on both, and public access has to be asked for
 * with `read.public: true`.
 */
function f4Session(App $app, AppUser $appUser): array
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

/**
 * The collection is opted in to app-user access (FIX-02B) and to public-key reads
 * (FIX-02B.1), so the record ACL is the only thing deciding who reads a record.
 */
function f4Fixture(): array
{
    $app = App::factory()->create();

    return [
        'app' => $app,
        'collection' => Collection::factory()->create([
            'app_id' => $app->id,
            'app_user_permissions' => [
                'create' => true, 'read' => true, 'update' => true, 'delete' => true,
            ],
            'public_key_permissions' => ['read' => true],
        ]),
        'owner' => AppUser::factory()->create(['app_id' => $app->id]),
        'other' => AppUser::factory()->create(['app_id' => $app->id]),
    ];
}

function f4Url(App $app, Collection $collection, ?Record $record = null): string
{
    $base = "/api/apps/{$app->id}/collections/{$collection->id}/records";

    return $record ? "{$base}/{$record->id}" : $base;
}

/**
 * ACL shapes that name no reader once validated() has rebuilt them. `read: {}` and a map
 * of unknown keys are dropped by validated() itself: an array whose nested rules all come
 * back empty does not survive, so `read: {}` beside a `write` grant used to leave a
 * write-only ACL. An empty list is kept (`read: {app_users: []}` validates to exactly
 * that, because the `.*` rule has nothing to expand into), as is `public: false`, so
 * those reach RecordService as a present `read` map that grants nobody.
 */
function f4AclWithoutReader(string $shape, int $ownerId): array
{
    $write = ['app_users' => [$ownerId]];
    $fieldAccess = ['readonly_fields' => ['app_users' => [(string) $ownerId => ['title']]]];

    return match ($shape) {
        'write only' => ['write' => $write],
        'read null' => ['read' => null, 'write' => $write],
        'field_access only' => ['field_access' => $fieldAccess],
        'empty read map beside write' => ['read' => [], 'write' => $write],
        'empty read app_users beside write' => ['read' => ['app_users' => []], 'write' => $write],
        'empty read app_users alone' => ['read' => ['app_users' => []]],
        'empty read app_users beside field_access' => ['read' => ['app_users' => []], 'field_access' => $fieldAccess],
        'empty read users beside write' => ['read' => ['users' => []], 'write' => $write],
        'empty read dashboard_users beside write' => ['read' => ['dashboard_users' => []], 'write' => $write],
        'empty read roles beside write' => ['read' => ['roles' => []], 'write' => $write],
        'every read list empty beside write and field_access' => [
            'read' => ['app_users' => [], 'users' => [], 'dashboard_users' => [], 'roles' => []],
            'write' => $write,
            'field_access' => $fieldAccess,
        ],
        'read public false beside write' => ['read' => ['public' => false], 'write' => $write],
        'read public false and empty app_users beside write' => ['read' => ['public' => false, 'app_users' => []], 'write' => $write],
        'unknown read key beside write' => ['read' => ['everyone' => true], 'write' => $write],
    };
}

dataset('f4 create acl without reader', [
    'write only',
    'read null',
    'field_access only',
    'empty read map beside write',
    'empty read app_users beside write',
    'empty read app_users alone',
    'empty read app_users beside field_access',
    'empty read users beside write',
    'empty read dashboard_users beside write',
    'empty read roles beside write',
    'every read list empty beside write and field_access',
    'read public false beside write',
    'read public false and empty app_users beside write',
    'unknown read key beside write',
]);

dataset('f4 update methods', ['PUT', 'PATCH']);

/*
|--------------------------------------------------------------------------
| Create: an ACL that names no reader becomes owner-only
|--------------------------------------------------------------------------
*/

test('an app-user create with an acl naming no reader is owner-only', function (string $shape): void {
    ['app' => $app, 'collection' => $collection, 'owner' => $owner, 'other' => $other] = f4Fixture();
    $sent = f4AclWithoutReader($shape, $owner->id);

    $id = $this->postJson(f4Url($app, $collection), [
        'data' => ['title' => 'private'],
        'acl' => $sent,
    ], f4Session($app, $owner))->assertCreated()->json('data.id');

    $record = Record::query()->findOrFail($id);

    // The read grant is replaced whole; everything beside it is stored as sent.
    expect($record->acl['read'])->toBe(['app_users' => [$owner->id]])
        ->and(array_diff_key($record->acl, ['read' => true]))->toEqual(array_diff_key($sent, ['read' => true]));

    $this->getJson(f4Url($app, $collection, $record), f4Session($app, $other))->assertNotFound();
    $this->getJson(f4Url($app, $collection), f4Session($app, $other))
        ->assertOk()
        ->assertJsonCount(0, 'data');

    $this->getJson(f4Url($app, $collection, $record), f4Session($app, $owner))->assertOk();
})->with('f4 create acl without reader');

test('the owner read grant is added and the rest of the acl is kept as sent', function (): void {
    ['app' => $app, 'collection' => $collection, 'owner' => $owner, 'other' => $other] = f4Fixture();

    $id = $this->postJson(f4Url($app, $collection), [
        'data' => ['title' => 'shared write'],
        'acl' => [
            'write' => ['app_users' => [$owner->id, $other->id]],
            'field_access' => ['readonly_fields' => ['app_users' => [(string) $other->id => ['title']]]],
        ],
    ], f4Session($app, $owner))->assertCreated()->json('data.id');

    $acl = Record::query()->findOrFail($id)->acl;

    expect($acl['read'])->toBe(['app_users' => [$owner->id]])
        ->and($acl['write'])->toBe(['app_users' => [$owner->id, $other->id]])
        ->and($acl['field_access']['readonly_fields']['app_users'][(string) $other->id])->toBe(['title']);
});

test('an absent, null or empty acl on create keeps the full owner default', function (mixed $acl): void {
    ['app' => $app, 'collection' => $collection, 'owner' => $owner, 'other' => $other] = f4Fixture();

    $payload = ['data' => ['title' => 'private']];

    if ($acl !== 'absent') {
        $payload['acl'] = $acl;
    }

    $id = $this->postJson(f4Url($app, $collection), $payload, f4Session($app, $owner))
        ->assertCreated()->json('data.id');

    $record = Record::query()->findOrFail($id);

    expect($record->acl['read'])->toBe(['app_users' => [$owner->id]])
        ->and($record->acl['write'])->toBe(['app_users' => [$owner->id]]);

    $this->getJson(f4Url($app, $collection, $record), f4Session($app, $other))->assertNotFound();
})->with([
    'absent' => ['absent'],
    'null' => [null],
    'empty' => [[]],
]);

test('an explicit public read grant on create is stored as sent and readable by another app user', function (): void {
    ['app' => $app, 'collection' => $collection, 'owner' => $owner, 'other' => $other] = f4Fixture();

    $id = $this->postJson(f4Url($app, $collection), [
        'data' => ['title' => 'announcement'],
        'acl' => ['read' => ['public' => true], 'write' => ['app_users' => [$owner->id]]],
    ], f4Session($app, $owner))->assertCreated()->json('data.id');

    $record = Record::query()->findOrFail($id);

    expect($record->acl['read'])->toBe(['public' => true]);

    $this->getJson(f4Url($app, $collection, $record), f4Session($app, $other))->assertOk();
});

test('a read grant that is present but public false is stored as the owner read grant', function (): void {
    ['app' => $app, 'collection' => $collection, 'owner' => $owner, 'other' => $other] = f4Fixture();

    $id = $this->postJson(f4Url($app, $collection), [
        'data' => ['title' => 'private'],
        'acl' => ['read' => ['public' => false], 'write' => ['app_users' => [$owner->id]]],
    ], f4Session($app, $owner))->assertCreated()->json('data.id');

    $record = Record::query()->findOrFail($id);

    // `public: false` grants nobody, like an absent flag; it is accepted, not refused,
    // and the stored grant names the owner instead.
    expect($record->acl['read'])->toBe(['app_users' => [$owner->id]])
        ->and($record->acl['write'])->toBe(['app_users' => [$owner->id]]);

    $this->getJson(f4Url($app, $collection, $record), f4Session($app, $other))->assertNotFound();
    $this->getJson(f4Url($app, $collection, $record), f4Session($app, $owner))->assertOk();
});

test('a non-empty app-user read grant on create is stored unchanged and grants exactly that user', function (): void {
    ['app' => $app, 'collection' => $collection, 'owner' => $owner, 'other' => $other] = f4Fixture();
    $stranger = AppUser::factory()->create(['app_id' => $app->id]);

    $id = $this->postJson(f4Url($app, $collection), [
        'data' => ['title' => 'shared'],
        'acl' => ['read' => ['app_users' => [$other->id]], 'write' => ['app_users' => [$owner->id]]],
    ], f4Session($app, $owner))->assertCreated()->json('data.id');

    $record = Record::query()->findOrFail($id);

    expect($record->acl)->toBe([
        'read' => ['app_users' => [$other->id]],
        'write' => ['app_users' => [$owner->id]],
    ]);

    $this->getJson(f4Url($app, $collection, $record), f4Session($app, $other))->assertOk();
    $this->getJson(f4Url($app, $collection, $record), f4Session($app, $owner))->assertOk();
    $this->getJson(f4Url($app, $collection, $record), f4Session($app, $stranger))->assertNotFound();
    $this->getJson(f4Url($app, $collection), f4Session($app, $stranger))
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

test('a public key cannot read an app-user record created without a read grant', function (): void {
    ['app' => $app, 'collection' => $collection, 'owner' => $owner] = f4Fixture();
    $headers = ['X-Mozia-App-Key' => AppKey::factory()->ofType(AppKeyType::JavascriptKey)->create(['app_id' => $app->id])->rawKey];

    // Control: the key does read a record with no ACL in this collection.
    $open = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $collection->id, 'acl' => null]);
    $this->getJson(f4Url($app, $collection, $open), $headers)->assertOk();

    $id = $this->postJson(f4Url($app, $collection), [
        'data' => ['title' => 'private'],
        'acl' => ['write' => ['app_users' => [$owner->id]]],
    ], f4Session($app, $owner))->assertCreated()->json('data.id');

    $this->getJson(f4Url($app, $collection, Record::query()->findOrFail($id)), $headers)->assertNotFound();
});

test('a public key still cannot read a record marked read.public true', function (): void {
    ['app' => $app, 'collection' => $collection, 'owner' => $owner, 'other' => $other] = f4Fixture();
    $headers = ['X-Mozia-App-Key' => AppKey::factory()->ofType(AppKeyType::JavascriptKey)->create(['app_id' => $app->id])->rawKey];

    // Pins current behaviour, not the intended one: canKeyRead admits a key only to rows
    // with no `read` grant, so `read.public: true` is public to app users but not to keys
    // (SEC-ACL-06, ADR #33 section 6). The F4 doc states this; change both together.
    $open = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $collection->id, 'acl' => null]);
    $this->getJson(f4Url($app, $collection, $open), $headers)->assertOk();

    $id = $this->postJson(f4Url($app, $collection), [
        'data' => ['title' => 'announcement'],
        'acl' => ['read' => ['public' => true], 'write' => ['app_users' => [$owner->id]]],
    ], f4Session($app, $owner))->assertCreated()->json('data.id');
    $record = Record::query()->findOrFail($id);

    $this->getJson(f4Url($app, $collection, $record), f4Session($app, $other))->assertOk();
    $this->getJson(f4Url($app, $collection, $record), $headers)->assertNotFound();
});

test('malformed acl input is still rejected on create', function (mixed $acl): void {
    ['app' => $app, 'collection' => $collection, 'owner' => $owner] = f4Fixture();

    $this->postJson(f4Url($app, $collection), ['data' => ['title' => 'x'], 'acl' => $acl], f4Session($app, $owner))
        ->assertStatus(422);

    expect(Record::query()->count())->toBe(0);
})->with([
    'acl string' => ['public'],
    'read string' => [['read' => 'everyone']],
    'read user not an integer' => [['read' => ['app_users' => ['abc']]]],
    'read public not a boolean' => [['read' => ['public' => 'yes']]],
]);

/*
|--------------------------------------------------------------------------
| Update: an ACL that would read as public by omission is refused
|--------------------------------------------------------------------------
*/

test('an app-user update to an acl naming no reader is refused and nothing is stored', function (string $method, string $shape, string $errorKey): void {
    ['app' => $app, 'collection' => $collection, 'owner' => $owner, 'other' => $other] = f4Fixture();
    $headers = f4Session($app, $owner);

    $id = $this->postJson(f4Url($app, $collection), ['data' => ['title' => 'before']], $headers)
        ->assertCreated()->json('data.id');
    $record = Record::query()->findOrFail($id);
    $aclBefore = $record->acl;

    $acl = match ($shape) {
        'null' => null,
        'write only' => ['write' => ['app_users' => [$owner->id]]],
        'read null' => ['read' => null, 'write' => ['app_users' => [$owner->id]]],
        'field_access only' => ['field_access' => ['readonly_fields' => ['app_users' => [(string) $owner->id => ['title']]]]],
    };

    $this->json($method, f4Url($app, $collection, $record), [
        'data' => ['title' => 'after'],
        'acl' => $acl,
    ], $headers)
        ->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors($errorKey);

    $fresh = $record->fresh();

    expect($fresh->acl)->toEqual($aclBefore)
        ->and($fresh->data['title'])->toBe('before');

    $this->getJson(f4Url($app, $collection, $record), f4Session($app, $other))->assertNotFound();
})->with('f4 update methods')->with([
    'null' => ['null', 'acl'],
    'write only' => ['write only', 'acl.read'],
    'read null' => ['read null', 'acl.read'],
    'field_access only' => ['field_access only', 'acl.read'],
]);

test('an app-user update with an empty read map stores a read grant naming the creator', function (string $method): void {
    ['app' => $app, 'collection' => $collection, 'owner' => $owner, 'other' => $other] = f4Fixture();
    $headers = f4Session($app, $owner);

    $id = $this->postJson(f4Url($app, $collection), [
        'data' => ['title' => 'x'],
        'acl' => ['read' => ['public' => true], 'write' => ['app_users' => [$owner->id]]],
    ], $headers)->assertCreated()->json('data.id');
    $record = Record::query()->findOrFail($id);

    $this->getJson(f4Url($app, $collection, $record), f4Session($app, $other))->assertOk();

    $this->json($method, f4Url($app, $collection, $record), [
        'acl' => ['read' => [], 'write' => ['app_users' => [$owner->id]]],
    ], $headers)->assertOk();

    // The creator is named in the ACL itself, not left to created_by: realtime and any
    // other consumer of the stored ACL then see the owner without knowing about F4.
    expect($record->fresh()->acl['read'])->toBe(['app_users' => [$owner->id]])
        ->and($record->fresh()->acl['write'])->toBe(['app_users' => [$owner->id]]);

    $this->getJson(f4Url($app, $collection, $record), f4Session($app, $other))->assertNotFound();
    $this->getJson(f4Url($app, $collection, $record), $headers)->assertOk();
})->with('f4 update methods');

test('an app-user update whose read map names nobody stores the creator as reader', function (string $method, array $read): void {
    ['app' => $app, 'collection' => $collection, 'owner' => $owner, 'other' => $other] = f4Fixture();
    $headers = f4Session($app, $owner);

    $id = $this->postJson(f4Url($app, $collection), ['data' => ['title' => 'x']], $headers)
        ->assertCreated()->json('data.id');
    $record = Record::query()->findOrFail($id);

    $this->json($method, f4Url($app, $collection, $record), ['acl' => ['read' => $read]], $headers)
        ->assertOk();

    expect($record->fresh()->acl)->toBe(['read' => ['app_users' => [$owner->id]]]);

    $this->getJson(f4Url($app, $collection, $record), f4Session($app, $other))->assertNotFound();
    $this->getJson(f4Url($app, $collection), f4Session($app, $other))
        ->assertOk()
        ->assertJsonCount(0, 'data');
    $this->getJson(f4Url($app, $collection, $record), $headers)->assertOk();
})->with('f4 update methods')->with([
    'empty read map' => [[]],
    'empty read app_users' => [['app_users' => []]],
    'empty read users' => [['users' => []]],
    'empty read dashboard_users' => [['dashboard_users' => []]],
    'empty read roles' => [['roles' => []]],
    'every read list empty' => [['app_users' => [], 'users' => [], 'dashboard_users' => [], 'roles' => []]],
    'read public false' => [['public' => false]],
    'read public false and empty app_users' => [['public' => false, 'app_users' => []]],
    'unknown read key only' => [['everyone' => true]],
]);

test('an app-user update whose read map names nobody keeps write and field_access as sent', function (string $method): void {
    ['app' => $app, 'collection' => $collection, 'owner' => $owner, 'other' => $other] = f4Fixture();
    $headers = f4Session($app, $owner);

    $id = $this->postJson(f4Url($app, $collection), [
        'data' => ['title' => 'x'],
        'acl' => ['read' => ['public' => true], 'write' => ['app_users' => [$owner->id]]],
    ], $headers)->assertCreated()->json('data.id');
    $record = Record::query()->findOrFail($id);

    $this->getJson(f4Url($app, $collection, $record), f4Session($app, $other))->assertOk();

    $fieldAccess = ['readonly_fields' => ['app_users' => [(string) $other->id => ['title']]]];

    $this->json($method, f4Url($app, $collection, $record), [
        'acl' => [
            'read' => ['public' => false, 'app_users' => [], 'roles' => []],
            'write' => ['app_users' => [$owner->id, $other->id]],
            'field_access' => $fieldAccess,
        ],
    ], $headers)->assertOk();

    $acl = $record->fresh()->acl;

    // A write grant never widens a read: the collaborator may write but not read.
    expect($acl['read'])->toBe(['app_users' => [$owner->id]])
        ->and($acl['write'])->toBe(['app_users' => [$owner->id, $other->id]])
        ->and($acl['field_access'])->toEqual($fieldAccess);

    $this->getJson(f4Url($app, $collection, $record), f4Session($app, $other))->assertNotFound();
    $this->getJson(f4Url($app, $collection), f4Session($app, $other))
        ->assertOk()
        ->assertJsonCount(0, 'data');
    $this->getJson(f4Url($app, $collection, $record), $headers)->assertOk();
})->with('f4 update methods');

test('the record owner can still make a record explicitly public', function (string $method): void {
    ['app' => $app, 'collection' => $collection, 'owner' => $owner, 'other' => $other] = f4Fixture();
    $headers = f4Session($app, $owner);

    $id = $this->postJson(f4Url($app, $collection), ['data' => ['title' => 'x']], $headers)
        ->assertCreated()->json('data.id');
    $record = Record::query()->findOrFail($id);

    $this->json($method, f4Url($app, $collection, $record), [
        'acl' => ['read' => ['public' => true], 'write' => ['app_users' => [$owner->id]]],
    ], $headers)->assertOk();

    $this->getJson(f4Url($app, $collection, $record), f4Session($app, $other))->assertOk();
})->with('f4 update methods');

test('the record owner can still share a record with a named app user', function (string $method): void {
    ['app' => $app, 'collection' => $collection, 'owner' => $owner, 'other' => $other] = f4Fixture();
    $headers = f4Session($app, $owner);

    $id = $this->postJson(f4Url($app, $collection), ['data' => ['title' => 'x']], $headers)
        ->assertCreated()->json('data.id');
    $record = Record::query()->findOrFail($id);

    $this->json($method, f4Url($app, $collection, $record), [
        'acl' => [
            'read' => ['app_users' => [$owner->id, $other->id]],
            'write' => ['app_users' => [$owner->id]],
        ],
    ], $headers)->assertOk();

    expect($record->fresh()->acl['read']['app_users'])->toBe([$owner->id, $other->id]);

    $this->getJson(f4Url($app, $collection, $record), f4Session($app, $other))->assertOk();
})->with('f4 update methods');

test('a non-empty read grant naming another app user is stored unchanged on update', function (string $method): void {
    ['app' => $app, 'collection' => $collection, 'owner' => $owner, 'other' => $other] = f4Fixture();
    $stranger = AppUser::factory()->create(['app_id' => $app->id]);
    $headers = f4Session($app, $owner);

    $id = $this->postJson(f4Url($app, $collection), ['data' => ['title' => 'x']], $headers)
        ->assertCreated()->json('data.id');
    $record = Record::query()->findOrFail($id);

    // The owner is not added to a grant that names someone: created_by admits them.
    $this->json($method, f4Url($app, $collection, $record), [
        'acl' => ['read' => ['app_users' => [$other->id]]],
    ], $headers)->assertOk();

    expect($record->fresh()->acl)->toBe(['read' => ['app_users' => [$other->id]]]);

    $this->getJson(f4Url($app, $collection, $record), f4Session($app, $other))->assertOk();
    $this->getJson(f4Url($app, $collection, $record), $headers)->assertOk();
    $this->getJson(f4Url($app, $collection, $record), f4Session($app, $stranger))->assertNotFound();
    $this->getJson(f4Url($app, $collection), f4Session($app, $stranger))
        ->assertOk()
        ->assertJsonCount(0, 'data');
})->with('f4 update methods');

test('a collaborator who is not the creator still cannot change the acl', function (string $method, mixed $acl): void {
    ['app' => $app, 'collection' => $collection, 'owner' => $owner, 'other' => $collaborator] = f4Fixture();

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
    $aclBefore = $record->acl;

    // Authorization is decided before the F4 check, so an ACL that would also be
    // refused as unsafe still answers 403 to someone who may not change it at all.
    $this->json($method, f4Url($app, $collection, $record), ['acl' => $acl], f4Session($app, $collaborator))
        ->assertForbidden();

    expect($record->fresh()->acl)->toEqual($aclBefore);
})->with('f4 update methods')->with([
    'a valid acl' => [['read' => ['public' => true], 'write' => ['app_users' => [999999]]]],
    'a null acl' => [null],
]);

test('an empty acl object on update leaves the acl untouched and applies the data', function (string $method, string $caller): void {
    ['app' => $app, 'collection' => $collection, 'owner' => $owner, 'other' => $collaborator] = f4Fixture();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'created_by' => $owner->id,
        'data' => ['title' => 'before'],
        'acl' => [
            'read' => ['app_users' => [$owner->id, $collaborator->id]],
            'write' => ['app_users' => [$owner->id, $collaborator->id]],
        ],
    ]);
    $storedAcl = fn (): ?string => DB::table('records')->where('id', $record->id)->value('acl');
    $aclBefore = $storedAcl();

    // Every SDK sends `{}` for an empty ACL object, and 1.1.0 treated it as "no ACL
    // change". It reads as public only if stored, so it is not stored: no 422 for the
    // creator, and no creator-only 403 for a collaborator, because no ACL is changing.
    $this->json($method, f4Url($app, $collection, $record), [
        'data' => ['title' => 'after'],
        'acl' => [],
    ], f4Session($app, $caller === 'owner' ? $owner : $collaborator))->assertOk();

    expect($storedAcl())->toBe($aclBefore)
        ->and($record->fresh()->data['title'])->toBe('after');
})->with('f4 update methods')->with(['owner', 'collaborator']);

/*
|--------------------------------------------------------------------------
| Keys, master keys and stored rows are unchanged
|--------------------------------------------------------------------------
*/

test('a key-written record with no acl stays readable by app users', function (): void {
    ['app' => $app, 'collection' => $collection, 'other' => $other] = f4Fixture();
    $key = AppKey::factory()->ofType(AppKeyType::RestApiKey)->create(['app_id' => $app->id]);

    $id = $this->postJson(f4Url($app, $collection), ['data' => ['title' => 'server']], [
        'X-Mozia-App-Key' => $key->rawKey,
    ])->assertCreated()->json('data.id');
    $record = Record::query()->findOrFail($id);

    expect($record->acl)->toBeNull()
        ->and($record->created_by)->toBeNull();

    $this->getJson(f4Url($app, $collection, $record), f4Session($app, $other))->assertOk();
});

test('a key-written acl without a read grant is stored as sent', function (): void {
    ['app' => $app, 'collection' => $collection, 'owner' => $owner, 'other' => $other] = f4Fixture();
    $key = AppKey::factory()->ofType(AppKeyType::RestApiKey)->create(['app_id' => $app->id]);

    $id = $this->postJson(f4Url($app, $collection), [
        'data' => ['title' => 'server'],
        'acl' => ['write' => ['app_users' => [$owner->id]]],
    ], ['X-Mozia-App-Key' => $key->rawKey])->assertCreated()->json('data.id');
    $record = Record::query()->findOrFail($id);

    expect($record->acl)->toBe(['write' => ['app_users' => [$owner->id]]]);

    $this->getJson(f4Url($app, $collection, $record), f4Session($app, $other))->assertOk();
});

test('a master key may still set an acl to null', function (string $method): void {
    ['app' => $app, 'collection' => $collection, 'owner' => $owner, 'other' => $other] = f4Fixture();
    $master = AppKey::factory()->ofType(AppKeyType::MasterKey)->create(['app_id' => $app->id]);

    $id = $this->postJson(f4Url($app, $collection), ['data' => ['title' => 'x']], f4Session($app, $owner))
        ->assertCreated()->json('data.id');
    $record = Record::query()->findOrFail($id);

    $this->json($method, f4Url($app, $collection, $record), ['acl' => null], [
        'X-Mozia-App-Key' => $master->rawKey,
    ])->assertOk();

    expect($record->fresh()->acl)->toBeNull();

    $this->getJson(f4Url($app, $collection, $record), f4Session($app, $other))->assertOk();
})->with('f4 update methods');

test('a stored app-user record with no read key keeps its meaning and is not rewritten', function (): void {
    ['app' => $app, 'collection' => $collection, 'owner' => $owner, 'other' => $other] = f4Fixture();

    // Written before F4: no data migration reinterprets it.
    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'created_by' => $owner->id,
        'data' => ['title' => 'legacy'],
        'acl' => ['write' => ['app_users' => [$owner->id]]],
    ]);

    $this->getJson(f4Url($app, $collection, $record), f4Session($app, $other))->assertOk();

    // A data-only update does not touch the ACL, so it is neither refused nor repaired.
    $this->putJson(f4Url($app, $collection, $record), ['data' => ['title' => 'edited']], f4Session($app, $owner))
        ->assertOk();

    $fresh = $record->fresh();

    expect($fresh->data['title'])->toBe('edited')
        ->and($fresh->acl)->toBe(['write' => ['app_users' => [$owner->id]]]);

    $this->getJson(f4Url($app, $collection, $record), f4Session($app, $other))->assertOk();
});
