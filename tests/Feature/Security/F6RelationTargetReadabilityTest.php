<?php

use App\Enums\AppKeyType;
use App\Models\User;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/**
 * F6 — a relation target an app user cannot read answers exactly like a missing one.
 *
 * RecordSchemaValidator checks that relation targets exist, nothing more, so an app user
 * got 201 for a relation to an existing record they cannot read and 422 for a missing one
 * (SEC-ORACLE-02) -- and could attach records to parents they cannot see (F3). For app
 * users the unreadable target is now refused with the very response a missing one gets:
 * same status, same keys in the same order, same message. Keys and dashboard users are
 * unchanged; `mozia.records.relation_require_readable = false` restores the old contract.
 * Relations to app_users follow the R4 rule (AppUserIdentityPrivacyTest).
 */
function f6rSession(App $app, AppUser $appUser): array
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

function f6rUrl(App $app, Collection $collection, ?Record $record = null): string
{
    $base = "/api/apps/{$app->id}/collections/{$collection->id}/records";

    return $record ? "{$base}/{$record->id}" : $base;
}

function f6rOwned(App $app, Collection $collection, AppUser $owner, array $data): Record
{
    return Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'created_by' => $owner->id,
        'data' => $data,
        'acl' => ['read' => ['app_users' => [$owner->id]], 'write' => ['app_users' => [$owner->id]]],
    ]);
}

/**
 * Two open collections. Alice owns a conversation Carol cannot read; Carol owns one she
 * can, and a probe she may update. `missing` names no conversation.
 *
 * @return array<string, mixed>
 */
function f6rFixture(): array
{
    $app = App::factory()->create();
    $all = ['create' => true, 'read' => true, 'update' => true, 'delete' => true];

    $conversations = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'conversations',
        'app_user_permissions' => $all,
        'schema' => ['fields' => [['name' => 'title', 'type' => 'string']]],
    ]);
    $probes = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'probes',
        'app_user_permissions' => $all,
        'schema' => ['fields' => [
            ['name' => 'label', 'type' => 'string'],
            ['name' => 'conv_ref', 'type' => 'relation', 'target_collection' => 'conversations', 'mode' => 'one'],
            ['name' => 'conv_refs', 'type' => 'relation', 'target_collection' => 'conversations', 'mode' => 'many'],
            ['name' => 'count', 'type' => 'integer'],
            ['name' => 'user_ref', 'type' => 'relation', 'target_collection' => 'app_users', 'mode' => 'one'],
        ]],
    ]);

    $alice = AppUser::factory()->create(['app_id' => $app->id]);
    $carol = AppUser::factory()->create(['app_id' => $app->id]);

    $hidden = f6rOwned($app, $conversations, $alice, ['title' => 'alice only']);
    $mine = f6rOwned($app, $conversations, $carol, ['title' => 'carol']);
    $shared = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $conversations->id,
        'created_by' => $alice->id,
        'data' => ['title' => 'shared with carol'],
        'acl' => [
            'read' => ['app_users' => [$alice->id, $carol->id]],
            'write' => ['app_users' => [$alice->id]],
        ],
    ]);
    $probe = f6rOwned($app, $probes, $carol, ['label' => 'mine']);

    return [
        'app' => $app,
        'conversations' => $conversations,
        'probes' => $probes,
        'alice' => $alice,
        'carol' => $carol,
        'hidden' => $hidden,
        'mine' => $mine,
        'shared' => $shared,
        'probe' => $probe,
        'missing' => (int) Record::query()->max('id') + 1000,
        'headers' => f6rSession($app, $carol),
    ];
}

/**
 * Sends the same write twice, once naming $existing and once $missing in place of the
 * ID placeholder, and returns both responses.
 *
 * @return array{0: \Illuminate\Testing\TestResponse, 1: \Illuminate\Testing\TestResponse}
 */
function f6rProbe(array $f, string $method, array $data, int $existing, int $missing, ?array $headers = null): array
{
    $url = $method === 'POST' ? f6rUrl($f['app'], $f['probes']) : f6rUrl($f['app'], $f['probes'], $f['probe']);
    $fill = fn (int $id): array => json_decode(str_replace('"ID"', (string) $id, json_encode($data)), true);

    return [
        test()->json($method, $url, ['data' => $fill($existing)], $headers ?? $f['headers']),
        test()->json($method, $url, ['data' => $fill($missing)], $headers ?? $f['headers']),
    ];
}

dataset('f6r writes', ['POST', 'PUT', 'PATCH']);

/*
|--------------------------------------------------------------------------
| Unreadable answers as missing
|--------------------------------------------------------------------------
*/

test('a relation to a record the app user cannot read answers exactly like a missing one', function (string $method): void {
    $f = f6rFixture();

    [$existing, $missing] = f6rProbe($f, $method, ['label' => 'probe', 'conv_ref' => 'ID'], $f['hidden']->id, $f['missing']);

    $missing->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('errors', ['data.conv_ref' => ['The conv_ref relation references missing records in conversations.']]);
    $existing->assertStatus(422);
    expect($existing->getContent())->toBe($missing->getContent());

    expect(Record::query()->where('collection_id', $f['probes']->id)->count())->toBe(1)
        ->and($f['probe']->fresh()->data)->toBe(['label' => 'mine']);
})->with('f6r writes');

test('a numeric string id is refused the same way', function (): void {
    $f = f6rFixture();

    [$existing, $missing] = f6rProbe($f, 'POST', ['conv_ref' => 'ID'], $f['hidden']->id, $f['missing']);
    $existingString = $this->postJson(f6rUrl($f['app'], $f['probes']), ['data' => ['conv_ref' => (string) $f['hidden']->id]], $f['headers']);

    expect($existing->getContent())->toBe($missing->getContent())
        ->and($existingString->getContent())->toBe($missing->getContent());
});

test('a target in a collection app users cannot read answers like a missing one', function (string $method): void {
    $f = f6rFixture();
    // The record carries no ACL, so only the collection gate hides it.
    $f['conversations']->update(['app_user_permissions' => null]);
    $open = Record::factory()->create([
        'app_id' => $f['app']->id,
        'collection_id' => $f['conversations']->id,
        'data' => ['title' => 'server only'],
        'acl' => null,
    ]);

    [$existing, $missing] = f6rProbe($f, $method, ['conv_ref' => 'ID'], $open->id, $f['missing']);

    $existing->assertStatus(422);
    expect($existing->getContent())->toBe($missing->getContent());
})->with('f6r writes');

test('many mode: one unreadable id among readable ones answers like one missing id', function (string $method): void {
    $f = f6rFixture();

    [$existing, $missing] = f6rProbe(
        $f,
        $method,
        ['conv_refs' => [$f['mine']->id, 'ID', $f['shared']->id]],
        $f['hidden']->id,
        $f['missing'],
    );

    $missing->assertStatus(422)
        ->assertJsonPath('errors', ['data.conv_refs' => ['The conv_refs relation references missing records in conversations.']]);
    expect($existing->getContent())->toBe($missing->getContent());
})->with('f6r writes');

test('other errors in the same body come back identically, in the same order', function (string $method): void {
    $f = f6rFixture();

    // A type error before the relation and one after it.
    [$existing, $missing] = f6rProbe(
        $f,
        $method,
        ['label' => 5, 'conv_ref' => 'ID', 'count' => 'many'],
        $f['hidden']->id,
        $f['missing'],
    );

    $missing->assertStatus(422);
    expect(array_keys($missing->json('errors')))->toBe(['data.label', 'data.conv_ref', 'data.count'])
        ->and($existing->getContent())->toBe($missing->getContent());
})->with('f6r writes');

/*
|--------------------------------------------------------------------------
| Readable targets and malformed values: unchanged
|--------------------------------------------------------------------------
*/

test('a relation to records the app user can read is accepted', function (): void {
    $f = f6rFixture();
    $public = Record::factory()->create([
        'app_id' => $f['app']->id,
        'collection_id' => $f['conversations']->id,
        'data' => ['title' => 'public'],
        'acl' => ['read' => ['public' => true]],
    ]);

    $id = $this->postJson(f6rUrl($f['app'], $f['probes']), ['data' => [
        'conv_ref' => $f['mine']->id,
        'conv_refs' => [$f['shared']->id, $public->id],
    ]], $f['headers'])->assertCreated()->json('data.id');

    $this->putJson(f6rUrl($f['app'], $f['probes'], $f['probe']), ['data' => ['conv_ref' => $f['shared']->id]], $f['headers'])
        ->assertOk();
    $this->patchJson(f6rUrl($f['app'], $f['probes'], $f['probe']), ['data' => ['conv_refs' => [$public->id]]], $f['headers'])
        ->assertOk();

    // ?include= resolves what the caller may read, as before.
    $this->getJson(f6rUrl($f['app'], $f['probes'], Record::query()->findOrFail($id)).'?include=conv_ref,conv_refs', $f['headers'])
        ->assertOk()
        ->assertJsonPath('data.included.conv_ref.data.title', 'carol')
        ->assertJsonCount(2, 'data.included.conv_refs');
});

test('a malformed relation value keeps its type error', function (): void {
    $f = f6rFixture();

    $this->postJson(f6rUrl($f['app'], $f['probes']), ['data' => ['conv_ref' => 'abc']], $f['headers'])
        ->assertStatus(422)
        ->assertJsonPath('errors', ['data.conv_ref' => ['The conv_ref field must be of type relation.']]);
});

test('an update that does not send the relation is not re-checked', function (): void {
    $f = f6rFixture();
    // A relation stored before the guard existed, or by a key.
    $f['probe']->update(['data' => ['label' => 'mine', 'conv_ref' => $f['hidden']->id]]);

    $this->patchJson(f6rUrl($f['app'], $f['probes'], $f['probe']), ['data' => ['label' => 'renamed']], $f['headers'])
        ->assertOk();

    expect($f['probe']->fresh()->data)->toBe(['label' => 'renamed', 'conv_ref' => $f['hidden']->id]);
});

/*
|--------------------------------------------------------------------------
| Opt-out, other principals, app_users
|--------------------------------------------------------------------------
*/

test('with the flag off the existence-only contract is back', function (string $method): void {
    config(['mozia.records.relation_require_readable' => false]);
    $f = f6rFixture();

    [$existing, $missing] = f6rProbe($f, $method, ['conv_ref' => 'ID'], $f['hidden']->id, $f['missing']);

    $existing->assertSuccessful();
    $missing->assertStatus(422)
        ->assertJsonPath('errors', ['data.conv_ref' => ['The conv_ref relation references missing records in conversations.']]);
})->with('f6r writes');

test('with the flag off an include still hides the unreadable target', function (): void {
    config(['mozia.records.relation_require_readable' => false]);
    $f = f6rFixture();

    $id = $this->postJson(f6rUrl($f['app'], $f['probes']), ['data' => ['conv_ref' => $f['hidden']->id]], $f['headers'])
        ->assertCreated()->json('data.id');

    $body = $this->getJson(f6rUrl($f['app'], $f['probes'], Record::query()->findOrFail($id)).'?include=conv_ref', $f['headers'])
        ->assertOk()
        ->assertJsonPath('data.included.conv_ref', null)
        ->getContent();

    expect($body)->not->toContain('alice only');
});

test('server keys and the dashboard owner still reference any existing record', function (string $who): void {
    $f = f6rFixture();
    $owner = User::factory()->create();
    $f['app']->update(['owner_id' => $owner->id]);
    $f['app']->users()->attach($owner->id, ['role' => 'admin']);

    $request = $who === 'dashboard owner'
        ? $this->actingAs($owner, 'sanctum')
        : $this->withHeaders([
            'X-Mozia-App-Key' => AppKey::factory()->ofType(AppKeyType::from($who))->create(['app_id' => $f['app']->id])->rawKey,
        ]);

    $request->postJson(f6rUrl($f['app'], $f['probes']), ['data' => ['conv_ref' => $f['hidden']->id]])
        ->assertCreated();
    $request->postJson(f6rUrl($f['app'], $f['probes']), ['data' => ['conv_ref' => $f['missing']]])
        ->assertStatus(422)
        ->assertJsonPath('errors', ['data.conv_ref' => ['The conv_ref relation references missing records in conversations.']]);
})->with([
    'dashboard owner' => ['dashboard owner'],
    'master key' => [AppKeyType::MasterKey->value],
    'rest api key' => [AppKeyType::RestApiKey->value],
]);

test('a relation to an app user the caller may not name answers like a missing one (R4)', function (): void {
    $f = f6rFixture();
    $missingUser = (int) AppUser::query()->max('id') + 1000;

    // This used to be the documented residual (201 for Alice, 422 for a missing id).
    // Carol's probe grants nobody but Carol, so Alice is refused exactly like a missing
    // id. Who may be named: AppUserIdentityPrivacyTest.
    $existing = $this->postJson(f6rUrl($f['app'], $f['probes']), ['data' => ['user_ref' => $f['alice']->id]], $f['headers']);
    $missing = $this->postJson(f6rUrl($f['app'], $f['probes']), ['data' => ['user_ref' => $missingUser]], $f['headers']);

    $missing->assertStatus(422)
        ->assertJsonPath('errors', ['data.user_ref' => ['The user_ref relation references missing app users.']]);
    expect($existing->getContent())->toBe($missing->getContent());
});

/*
|--------------------------------------------------------------------------
| Edges of "missing": deleted, foreign and misplaced ids; repeats and mixes
|--------------------------------------------------------------------------
*/

test('soft-deleted, other-app and other-collection ids answer like a missing one', function (string $method, string $case): void {
    $f = f6rFixture();

    $target = match ($case) {
        'soft-deleted, was readable' => f6rOwned($f['app'], $f['conversations'], $f['carol'], ['title' => 'gone']),
        'soft-deleted, was unreadable' => f6rOwned($f['app'], $f['conversations'], $f['alice'], ['title' => 'gone']),
        'conversation of another app' => (function (): Record {
            $other = App::factory()->create();

            return Record::factory()->create([
                'app_id' => $other->id,
                'collection_id' => Collection::factory()->create([
                    'app_id' => $other->id,
                    'name' => 'conversations',
                    'app_user_permissions' => ['create' => true, 'read' => true],
                ])->id,
                'data' => ['title' => 'elsewhere'],
                'acl' => null,
            ]);
        })(),
        // Carol's own probe: readable, but not a conversation.
        'record of another collection' => $f['probe'],
    };

    if (str_starts_with($case, 'soft-deleted')) {
        $target->delete();
    }

    [$existing, $missing] = f6rProbe($f, $method, ['conv_ref' => 'ID'], $target->id, $f['missing']);

    $missing->assertStatus(422)
        ->assertJsonPath('errors', ['data.conv_ref' => ['The conv_ref relation references missing records in conversations.']]);
    expect($existing->getContent())->toBe($missing->getContent());
})->with('f6r writes')->with([
    'soft-deleted, was readable',
    'soft-deleted, was unreadable',
    'conversation of another app',
    'record of another collection',
]);

test('many mode: repeated, mixed and string ids answer like missing ones', function (string $method, string $shape): void {
    $f = f6rFixture();

    $value = match ($shape) {
        'repeated' => ['ID', 'ID', $f['mine']->id],
        'next to a missing id' => ['ID', $f['missing'] + 1],
        'next to a soft-deleted id' => ['ID', tap(f6rOwned($f['app'], $f['conversations'], $f['carol'], ['title' => 'gone']))->delete()->id],
    };

    [$existing, $missing] = f6rProbe($f, $method, ['conv_refs' => $value], $f['hidden']->id, $f['missing']);

    $missing->assertStatus(422)
        ->assertJsonPath('errors', ['data.conv_refs' => ['The conv_refs relation references missing records in conversations.']]);
    expect($existing->getContent())->toBe($missing->getContent());

    $asStrings = fn (int $id) => $this->postJson(
        f6rUrl($f['app'], $f['probes']),
        ['data' => ['conv_refs' => [(string) $id, (string) $f['mine']->id]]],
        $f['headers'],
    );
    expect($asStrings($f['hidden']->id)->getContent())->toBe($asStrings($f['missing'])->getContent());
})->with('f6r writes')->with(['repeated', 'next to a missing id', 'next to a soft-deleted id']);

/*
|--------------------------------------------------------------------------
| The override value
|--------------------------------------------------------------------------
*/

test('the override turns the guard off only for an explicit off value', function (?string $value, bool $enabled): void {
    $name = 'MOZIA_RECORDS_RELATION_REQUIRE_READABLE';

    try {
        if ($value === null) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
        } else {
            putenv("{$name}={$value}");
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
        }

        $config = require base_path('config/mozia.php');

        expect($config['records']['relation_require_readable'])->toBe($enabled);
    } finally {
        putenv($name);
        unset($_ENV[$name], $_SERVER[$name]);
    }
})->with([
    'unset' => [null, true],
    'empty' => ['', true],
    'true' => ['true', true],
    '1' => ['1', true],
    'null' => ['null', true],
    'an unrecognised value' => ['disabled', true],
    'false' => ['false', false],
    'FALSE' => ['FALSE', false],
    '0' => ['0', false],
    'off' => ['off', false],
    'Off' => ['Off', false],
    'no' => ['no', false],
    'NO' => ['NO', false],
]);
