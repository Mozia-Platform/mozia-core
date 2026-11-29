<?php

use App\Enums\AppKeyType;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Files\app\Models\File;
use Modules\Records\app\Models\Record;

/**
 * R4 / SEC-ORACLE-03 -- an app user cannot tell whether another app user exists, nor read
 * their name.
 *
 * A relation to `app_users` answered 201 for an existing id and 422 for a missing one, and
 * `?include=` then returned that user's display name and signup time: any app user could
 * harvest the roster. A file upload's ACL answered the same existence question.
 *
 * For an app-user principal a relation may now name the caller, the app users the
 * record's ACL grants, and ids already on a record they can read -- without an existence
 * check. Any other id gets the response a missing app user gets, byte for byte. Includes
 * show app users and public keys only the id of anyone but the caller. Keys and dashboard
 * members keep the existence check and the names. docs/operations/IDENTIFIER_DISCLOSURE.md.
 */
function r4Session(App $app, AppUser $appUser): array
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

function r4Key(App $app, AppKeyType $type): array
{
    return ['X-Mozia-App-Key' => AppKey::factory()->ofType($type)->create(['app_id' => $app->id])->rawKey];
}

function r4Url(App $app, Collection $collection, ?Record $record = null): string
{
    $base = "/api/apps/{$app->id}/collections/{$collection->id}/records";

    return $record ? "{$base}/{$record->id}" : $base;
}

/**
 * One open `tasks` collection (app users may do everything, public keys may read). Carol
 * is the caller and owns `probe`, whose ACL names only her. Alice and Bob exist; `missing`
 * names no app user.
 *
 * @return array<string, mixed>
 */
function r4Fixture(): array
{
    $app = App::factory()->create();

    $tasks = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'tasks',
        'app_user_permissions' => ['create' => true, 'read' => true, 'update' => true, 'delete' => true],
        'public_key_permissions' => ['read' => true],
        'schema' => ['fields' => [
            ['name' => 'title', 'type' => 'string'],
            ['name' => 'assignee', 'type' => 'relation', 'target_collection' => 'app_users', 'mode' => 'one'],
            ['name' => 'watchers', 'type' => 'relation', 'target_collection' => 'app_users', 'mode' => 'many'],
            ['name' => 'count', 'type' => 'integer'],
        ]],
    ]);

    $alice = AppUser::factory()->create(['app_id' => $app->id, 'name' => 'Alice R4', 'email' => 'alice@r4.test']);
    $bob = AppUser::factory()->create(['app_id' => $app->id, 'name' => 'Bob R4', 'email' => 'bob@r4.test']);
    $carol = AppUser::factory()->create(['app_id' => $app->id, 'name' => 'Carol R4', 'email' => 'carol@r4.test']);

    $probe = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $tasks->id,
        'created_by' => $carol->id,
        'data' => ['title' => 'mine'],
        'acl' => ['read' => ['app_users' => [$carol->id]], 'write' => ['app_users' => [$carol->id]]],
    ]);

    return [
        'app' => $app,
        'tasks' => $tasks,
        'alice' => $alice,
        'bob' => $bob,
        'carol' => $carol,
        'probe' => $probe,
        'missing' => (int) AppUser::query()->max('id') + 1000,
        'headers' => r4Session($app, $carol),
    ];
}

/**
 * The same write as Carol twice, with $existing and then $missing in place of "ID".
 *
 * @return array{0: TestResponse, 1: TestResponse}
 */
function r4Probe(array $f, string $method, array $data, int $existing, int $missing): array
{
    $url = $method === 'POST' ? r4Url($f['app'], $f['tasks']) : r4Url($f['app'], $f['tasks'], $f['probe']);
    $fill = fn (int $id): array => json_decode(str_replace('"ID"', (string) $id, json_encode($data)), true);

    return [
        test()->json($method, $url, ['data' => $fill($existing)], $f['headers']),
        test()->json($method, $url, ['data' => $fill($missing)], $f['headers']),
    ];
}

dataset('r4 writes', ['POST', 'PUT', 'PATCH']);

/*
|--------------------------------------------------------------------------
| 1. Relations: an app user the caller may not name answers as missing
|--------------------------------------------------------------------------
*/

test('a relation to an app user the caller may not name answers exactly like a missing one', function (string $method): void {
    $f = r4Fixture();

    [$existing, $missing] = r4Probe($f, $method, ['title' => 'probe', 'assignee' => 'ID'], $f['alice']->id, $f['missing']);

    $missing->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('errors', ['data.assignee' => ['The assignee relation references missing app users.']]);
    expect($existing->getContent())->toBe($missing->getContent());

    // Nothing was written either way.
    expect(Record::query()->where('collection_id', $f['tasks']->id)->count())->toBe(1)
        ->and($f['probe']->fresh()->data)->toBe(['title' => 'mine']);
})->with('r4 writes');

test('many mode and the other errors in the body come back identically', function (string $method): void {
    $f = r4Fixture();

    [$existing, $missing] = r4Probe(
        $f,
        $method,
        ['title' => 5, 'watchers' => [$f['carol']->id, 'ID'], 'count' => 'many'],
        $f['alice']->id,
        $f['missing'],
    );

    $missing->assertStatus(422);
    expect(array_keys($missing->json('errors')))->toBe(['data.title', 'data.watchers', 'data.count'])
        ->and($missing->json('errors')['data.watchers'])->toBe(['The watchers relation references missing app users.'])
        ->and($existing->getContent())->toBe($missing->getContent());
})->with('r4 writes');

test('a numeric string id is refused the same way', function (): void {
    $f = r4Fixture();

    [, $missing] = r4Probe($f, 'POST', ['assignee' => 'ID'], $f['alice']->id, $f['missing']);
    $existingString = $this->postJson(r4Url($f['app'], $f['tasks']), ['data' => ['assignee' => (string) $f['alice']->id]], $f['headers']);

    expect($existingString->getContent())->toBe($missing->getContent());
});

/*
|--------------------------------------------------------------------------
| 1b. Who may be named
|--------------------------------------------------------------------------
*/

test('the caller may name themselves', function (): void {
    $f = r4Fixture();

    $this->postJson(r4Url($f['app'], $f['tasks']), ['data' => [
        'assignee' => $f['carol']->id,
        'watchers' => [$f['carol']->id],
    ]], $f['headers'])
        ->assertCreated()
        ->assertJsonPath('data.data.assignee', $f['carol']->id);

    $this->patchJson(r4Url($f['app'], $f['tasks'], $f['probe']), ['data' => ['assignee' => $f['carol']->id]], $f['headers'])
        ->assertOk();
});

test('app users the record ACL grants may be named, and the answer does not depend on their existence', function (): void {
    $f = r4Fixture();
    $create = fn (int $id): TestResponse => $this->postJson(r4Url($f['app'], $f['tasks']), [
        'data' => ['title' => 'shared', 'assignee' => $id, 'watchers' => [$f['carol']->id, $id]],
        'acl' => ['read' => ['app_users' => [$f['carol']->id, $id]], 'write' => ['app_users' => [$f['carol']->id]]],
    ], $f['headers']);

    $existing = $create($f['alice']->id)->assertCreated();
    $missing = $create($f['missing'])->assertCreated();

    // Stored as sent, as the ACL grant itself always was.
    expect(Record::query()->findOrFail($existing->json('data.id'))->data['assignee'])->toBe($f['alice']->id)
        ->and(Record::query()->findOrFail($missing->json('data.id'))->data['assignee'])->toBe($f['missing']);

    // A write grant counts as well.
    $this->postJson(r4Url($f['app'], $f['tasks']), [
        'data' => ['assignee' => $f['bob']->id],
        'acl' => ['read' => ['app_users' => [$f['carol']->id]], 'write' => ['app_users' => [$f['carol']->id, $f['bob']->id]]],
    ], $f['headers'])->assertCreated();
});

test('an owner replacing the ACL may name the users of the new ACL', function (): void {
    $f = r4Fixture();

    $this->putJson(r4Url($f['app'], $f['tasks'], $f['probe']), [
        'data' => ['assignee' => $f['bob']->id],
        'acl' => ['read' => ['app_users' => [$f['carol']->id, $f['bob']->id]], 'write' => ['app_users' => [$f['carol']->id]]],
    ], $f['headers'])->assertOk();

    expect($f['probe']->fresh()->data['assignee'])->toBe($f['bob']->id);
});

test('a collaborator may keep values already on the record and name the stored ACL\'s users', function (): void {
    $f = r4Fixture();
    $dave = AppUser::factory()->create(['app_id' => $f['app']->id]);
    // Alice's task, shared with Carol; Bob was assigned by a server key and is not in the ACL.
    $task = Record::factory()->create([
        'app_id' => $f['app']->id,
        'collection_id' => $f['tasks']->id,
        'created_by' => $f['alice']->id,
        'data' => ['title' => 'shared', 'assignee' => $f['bob']->id, 'watchers' => [$f['bob']->id]],
        'acl' => [
            'read' => ['app_users' => [$f['alice']->id, $f['carol']->id]],
            'write' => ['app_users' => [$f['alice']->id, $f['carol']->id]],
        ],
    ]);
    $url = r4Url($f['app'], $f['tasks'], $task);

    // Re-sending the whole record keeps working.
    $this->putJson($url, ['data' => ['title' => 'renamed', 'assignee' => $f['bob']->id, 'watchers' => [$f['bob']->id]]], $f['headers'])
        ->assertOk();
    // Alice is granted by the stored ACL.
    $this->patchJson($url, ['data' => ['assignee' => $f['alice']->id]], $f['headers'])
        ->assertOk();

    // Dave is neither: refused like a missing id.
    $existing = $this->patchJson($url, ['data' => ['watchers' => [$f['bob']->id, $dave->id]]], $f['headers']);
    $missing = $this->patchJson($url, ['data' => ['watchers' => [$f['bob']->id, $f['missing']]]], $f['headers']);

    $missing->assertStatus(422)
        ->assertJsonPath('errors', ['data.watchers' => ['The watchers relation references missing app users.']]);
    expect($existing->getContent())->toBe($missing->getContent())
        ->and($task->fresh()->data)->toBe(['title' => 'renamed', 'assignee' => $f['alice']->id, 'watchers' => [$f['bob']->id]]);
});

/*
|--------------------------------------------------------------------------
| 1c. Trusted principals and the override
|--------------------------------------------------------------------------
*/

test('keys and the dashboard owner keep the existence check', function (string $who): void {
    $f = r4Fixture();
    $owner = User::factory()->create();
    $f['app']->update(['owner_id' => $owner->id]);
    $f['app']->users()->attach($owner->id, ['role' => 'admin']);

    $request = $who === 'dashboard owner'
        ? $this->actingAs($owner, 'sanctum')
        : $this->withHeaders(r4Key($f['app'], AppKeyType::from($who)));

    $request->postJson(r4Url($f['app'], $f['tasks']), ['data' => ['assignee' => $f['alice']->id]])
        ->assertCreated();
    $request->postJson(r4Url($f['app'], $f['tasks']), ['data' => ['assignee' => $f['missing']]])
        ->assertStatus(422)
        ->assertJsonPath('errors', ['data.assignee' => ['The assignee relation references missing app users.']]);
})->with([
    'dashboard owner' => ['dashboard owner'],
    'master key' => [AppKeyType::MasterKey->value],
    'rest api key' => [AppKeyType::RestApiKey->value],
]);

test('with the readability override off the existence-only contract is back', function (): void {
    config(['mozia.records.relation_require_readable' => false]);
    $f = r4Fixture();

    [$existing, $missing] = r4Probe($f, 'POST', ['assignee' => 'ID'], $f['alice']->id, $f['missing']);

    $existing->assertCreated();
    $missing->assertStatus(422)
        ->assertJsonPath('errors', ['data.assignee' => ['The assignee relation references missing app users.']]);
});

/*
|--------------------------------------------------------------------------
| 2. ?include= on a relation to app_users
|--------------------------------------------------------------------------
*/

/** @return array<string, mixed> */
function r4Withheld(int $id, App $app): array
{
    return ['id' => $id, 'app_id' => $app->id, 'data' => [], 'created_at' => null, 'updated_at' => null];
}

test('an app user sees only the id of another app user, existing or not, and their own name', function (): void {
    $f = r4Fixture();
    $task = Record::factory()->create([
        'app_id' => $f['app']->id,
        'collection_id' => $f['tasks']->id,
        'created_by' => $f['carol']->id,
        'data' => ['assignee' => $f['alice']->id, 'watchers' => [$f['carol']->id, $f['alice']->id, $f['missing']]],
        'acl' => ['read' => ['app_users' => [$f['carol']->id]], 'write' => ['app_users' => [$f['carol']->id]]],
    ]);
    $dangling = Record::factory()->create([
        'app_id' => $f['app']->id,
        'collection_id' => $f['tasks']->id,
        'created_by' => $f['carol']->id,
        'data' => ['assignee' => $f['missing']],
        'acl' => ['read' => ['app_users' => [$f['carol']->id]], 'write' => ['app_users' => [$f['carol']->id]]],
    ]);

    $response = $this->getJson(r4Url($f['app'], $f['tasks'], $task).'?include=assignee,watchers', $f['headers'])
        ->assertOk()
        ->assertJsonPath('data.included.assignee', r4Withheld($f['alice']->id, $f['app']))
        ->assertJsonCount(3, 'data.included.watchers')
        ->assertJsonPath('data.included.watchers.0.id', $f['carol']->id)
        ->assertJsonPath('data.included.watchers.0.data.name', 'Carol R4')
        ->assertJsonPath('data.included.watchers.1', r4Withheld($f['alice']->id, $f['app']))
        ->assertJsonPath('data.included.watchers.2', r4Withheld($f['missing'], $f['app']));

    // `data` is an empty object, the shape of an app user's `data`.
    expect($response->getContent())->toContain('"assignee":{"id":'.$f['alice']->id.',"app_id":'.$f['app']->id.',"data":{},"created_at":null,"updated_at":null}')
        ->and($response->getContent())->not->toContain('Alice R4')
        ->and($response->getContent())->not->toContain('alice@r4.test')
        ->and($response->getContent())->not->toContain('carol@r4.test');

    // A missing id answers in the same shape: nothing tells the two apart.
    $this->getJson(r4Url($f['app'], $f['tasks'], $dangling).'?include=assignee', $f['headers'])
        ->assertOk()
        ->assertJsonPath('data.included.assignee', r4Withheld($f['missing'], $f['app']));

    // The listing resolves the same way.
    $this->getJson(r4Url($f['app'], $f['tasks']).'?include=assignee', $f['headers'])
        ->assertOk()
        ->assertDontSee('Alice R4');
});

test('a public key sees only the id of an included app user', function (AppKeyType $type): void {
    $f = r4Fixture();
    $task = Record::factory()->create([
        'app_id' => $f['app']->id,
        'collection_id' => $f['tasks']->id,
        'created_by' => $f['alice']->id,
        'data' => ['title' => 'public', 'assignee' => $f['alice']->id],
        'acl' => ['write' => ['app_users' => [$f['alice']->id]]],
    ]);

    $response = $this->getJson(r4Url($f['app'], $f['tasks'], $task).'?include=assignee', r4Key($f['app'], $type))
        ->assertOk()
        ->assertJsonPath('data.data.title', 'public')
        ->assertJsonPath('data.included.assignee', r4Withheld($f['alice']->id, $f['app']));

    expect($response->getContent())->not->toContain('Alice R4');
})->with([
    'javascript key' => AppKeyType::JavascriptKey,
    'client key' => AppKeyType::ClientKey,
]);

test('secret and master keys and the dashboard owner still get the included app user', function (string $who): void {
    $f = r4Fixture();
    $owner = User::factory()->create();
    $f['app']->update(['owner_id' => $owner->id]);
    $f['app']->users()->attach($owner->id, ['role' => 'admin']);
    $task = Record::factory()->create([
        'app_id' => $f['app']->id,
        'collection_id' => $f['tasks']->id,
        'data' => ['title' => 'server', 'assignee' => $f['alice']->id],
        'acl' => null,
    ]);

    $request = $who === 'dashboard owner'
        ? $this->actingAs($owner, 'sanctum')
        : $this->withHeaders(r4Key($f['app'], AppKeyType::from($who)));

    $request->getJson(r4Url($f['app'], $f['tasks'], $task).'?include=assignee')
        ->assertOk()
        ->assertJsonPath('data.included.assignee.id', $f['alice']->id)
        ->assertJsonPath('data.included.assignee.data.name', 'Alice R4');
})->with([
    'dashboard owner' => ['dashboard owner'],
    'master key' => [AppKeyType::MasterKey->value],
]);

/*
|--------------------------------------------------------------------------
| 3. File upload ACLs
|--------------------------------------------------------------------------
*/

test('an app user upload answers the same for an existing and a missing ACL id, and stores only app users', function (): void {
    Storage::fake('local');
    $f = r4Fixture();
    $upload = fn (int $id): TestResponse => $this->postJson("/api/apps/{$f['app']->id}/files", [
        'file' => UploadedFile::fake()->create('shared.txt', 1, 'text/plain'),
        'acl' => ['read' => ['app_users' => [$id]], 'write' => ['users' => [$id]]],
    ], $f['headers']);

    $existing = $upload($f['alice']->id)->assertCreated();
    $missing = $upload($f['missing'])->assertCreated();

    $comparable = fn (TestResponse $r): array => Arr::except($r->json('data'), ['id', 'created_at', 'updated_at']);
    expect($comparable($existing))->toBe($comparable($missing));

    // Integrity is kept: no grant is stored for an id with no app user behind it.
    expect(File::query()->findOrFail($existing->json('data.id'))->acl)
        ->toBe(['read' => ['app_users' => [$f['alice']->id]], 'write' => ['users' => [$f['alice']->id]]])
        ->and(File::query()->findOrFail($missing->json('data.id'))->acl)
        ->toBe(['read' => ['app_users' => []], 'write' => ['users' => []]]);

    // The grant that was kept works.
    $this->get("/api/apps/{$f['app']->id}/files/{$existing->json('data.id')}", r4Session($f['app'], $f['alice']))
        ->assertDownload('shared.txt');
});

test('a key upload keeps the 422 for an id that is not an app user', function (): void {
    Storage::fake('local');
    $f = r4Fixture();

    $this->postJson("/api/apps/{$f['app']->id}/files", [
        'file' => UploadedFile::fake()->create('server.txt', 1),
        'acl' => ['read' => ['app_users' => [$f['missing']]]],
    ], r4Key($f['app'], AppKeyType::MasterKey))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['acl.read.app_users.0']);
});

/*
|--------------------------------------------------------------------------
| 5. Account lookups by email answer uniformly
|--------------------------------------------------------------------------
*/

test('login answers an unknown address and a wrong password identically', function (): void {
    $app = App::factory()->create();
    AppUser::factory()->create(['app_id' => $app->id, 'email' => 'known@r4.test', 'password' => 'correct-password']);

    $known = $this->postJson("/api/apps/{$app->id}/auth/login", ['email' => 'known@r4.test', 'password' => 'wrong-password']);
    $unknown = $this->postJson("/api/apps/{$app->id}/auth/login", ['email' => 'unknown@r4.test', 'password' => 'wrong-password']);

    $known->assertStatus(422);
    expect($unknown->getContent())->toBe($known->getContent());
});

test('login checks a password hash for an unknown address too', function (): void {
    $app = App::factory()->create();
    // A real bcrypt hash: the stand-in is kept for the process, so later tests check
    // against it with the real hasher.
    Hash::shouldReceive('make')->zeroOrMoreTimes()->andReturn(password_hash('r4-stand-in', PASSWORD_BCRYPT, ['cost' => 4]));
    Hash::shouldReceive('check')->once()->andReturnFalse();

    $this->postJson("/api/apps/{$app->id}/auth/login", ['email' => 'nobody@r4.test', 'password' => 'whatever'])
        ->assertStatus(422);
});

test('forgot-password answers an unknown address like a known one', function (): void {
    $app = App::factory()->create();
    AppUser::factory()->create(['app_id' => $app->id, 'email' => 'known@r4.test']);

    $known = $this->postJson("/api/apps/{$app->id}/auth/forgot-password", ['email' => 'known@r4.test'])->assertOk();
    $unknown = $this->postJson("/api/apps/{$app->id}/auth/forgot-password", ['email' => 'unknown@r4.test'])->assertOk();

    expect($unknown->getContent())->toBe($known->getContent());
});
