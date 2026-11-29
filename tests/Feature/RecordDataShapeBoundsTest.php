<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/*
|--------------------------------------------------------------------------
| A.8 -- what record `data` preserves, and where it stops (Core 1.1.2)
|--------------------------------------------------------------------------
|
| #44 (R6) made REST return `data` as stored and merge updates by key. One limit is left
| and is documented, not fixed: Laravel decodes the request body with json_decode(...,
| true), where a JSON object and a JSON array are both PHP arrays. Before validation runs,
|
| - an object whose keys are exactly "0", "1", ... "n-1", in that order, is the same
|   PHP array as the list of its values, and is stored and returned as that list;
| - an empty object `{}` is the same PHP array as `[]`, and is stored and returned as `[]`;
|
| at any depth below the top level. Every other object keeps its keys. Since 1.2.0 (Stage 2,
| contract 4.11) top-level `data` is always a JSON object (G1), and a map with keys exactly
| 0..n-1 sent in another order is the list too (G3), so every engine stores and returns the
| same shape. These tests pin that boundary, the
| values that do round-trip (nulls, booleans, unicode, large numbers), and the update
| merge, through the HTTP API and the stored JSON, so they hold on every engine the suite
| runs on. A JSON shape is read from the raw text: `list` or `object`.
*/

/**
 * @return array{app: App, collection: Collection, admin: User}
 */
function a8Fixture(): array
{
    $admin = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $admin->id]);
    $app->users()->attach($admin->id, ['role' => 'admin']);

    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'shapes',
        'schema' => null,
        'app_user_permissions' => ['create' => true, 'read' => true, 'update' => true, 'delete' => true],
    ]);

    return compact('app', 'collection', 'admin');
}

function a8Url(array $f, ?int $recordId = null): string
{
    $base = "/api/apps/{$f['app']->id}/collections/{$f['collection']->id}/records";

    return $recordId === null ? $base : "{$base}/{$recordId}";
}

/** Send $json exactly as written, as the dashboard owner. */
function a8Send(array $f, string $method, string $url, string $json): TestResponse
{
    return test()->actingAs($f['admin'], 'sanctum')->call($method, $url, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ], $json);
}

/** Create a record from a raw `data` JSON text and return its id. */
function a8Create(array $f, string $dataJson): int
{
    return (int) a8Send($f, 'POST', a8Url($f), '{"data":'.$dataJson.'}')->assertCreated()->json('data.id');
}

/**
 * The JSON shape at a dotted path of a JSON text: 'list', 'object', or the PHP type of a
 * scalar. Objects are decoded as objects, so `{}` and `[]` stay apart.
 */
function a8Shape(string $json, string $path): string
{
    $node = json_decode($json);

    foreach (explode('.', $path) as $segment) {
        $node = is_array($node) ? $node[(int) $segment] : $node->{$segment};
    }

    return match (true) {
        is_array($node) => 'list',
        $node instanceof stdClass => 'object',
        default => get_debug_type($node),
    };
}

/** The record's `data` as the database holds it. */
function a8Stored(int $recordId): string
{
    return (string) DB::table('records')->where('id', $recordId)->value('data');
}

/*
|--------------------------------------------------------------------------
| The boundary: which objects keep their keys
|--------------------------------------------------------------------------
*/

dataset('a8 maps', [
    'sparse numeric keys' => ['{"10":"a","20":"b"}', 'object', [10 => 'a', 20 => 'b']],
    'numeric keys from 1' => ['{"1":"a","2":"b"}', 'object', [1 => 'a', 2 => 'b']],
    'zero-padded keys' => ['{"00":"a","01":"b"}', 'object', ['00' => 'a', '01' => 'b']],
    'a negative key' => ['{"-1":"a","0":"b"}', 'object', [-1 => 'a', 0 => 'b']],
    'numeric and string keys' => ['{"0":"a","x":"b"}', 'object', [0 => 'a', 'x' => 'b']],
    'string keys' => ['{"k":"v"}', 'object', ['k' => 'v']],
    'keys 0..n-1 in order' => ['{"0":"a","1":"b"}', 'list', ['a', 'b']],
    'keys 0..n-1 out of order (G3)' => ['{"1":"b","0":"a"}', 'list', ['a', 'b']],
    'an empty object' => ['{}', 'list', []],
    'an empty list' => ['[]', 'list', []],
    'a list' => ['["a","b"]', 'list', ['a', 'b']],
    'keys 0..n-1 inside a list' => ['[{"0":"x"}]', 'list', [['x']]],
]);

test('an object keeps its keys unless they are exactly 0..n-1; {} is stored as []', function (string $sent, string $shape, array $value): void {
    $f = a8Fixture();

    $created = a8Send($f, 'POST', a8Url($f), '{"data":{"m":'.$sent.',"nested":{"deep":'.$sent.'}}}')->assertCreated();
    $id = (int) $created->json('data.id');
    $shown = $this->actingAs($f['admin'], 'sanctum')->getJson(a8Url($f, $id))->assertOk();

    foreach (['m', 'nested.deep'] as $path) {
        expect(a8Shape((string) $created->getContent(), "data.data.{$path}"))->toBe($shape)
            ->and(a8Shape((string) $shown->getContent(), "data.data.{$path}"))->toBe($shape)
            ->and(a8Shape(a8Stored($id), $path))->toBe($shape)
            ->and($shown->json("data.data.{$path}"))->toEqual($value);
    }
})->with('a8 maps');

test('a top-level data map with keys 0..n-1 is an object (G1), and merging a key into it keeps it one', function (string $method): void {
    $f = a8Fixture();

    $created = a8Send($f, 'POST', a8Url($f), '{"data":{"0":"a","1":"b"}}')->assertCreated();
    $id = (int) $created->json('data.id');

    expect(a8Shape((string) $created->getContent(), 'data.data'))->toBe('object')
        ->and(a8Shape(a8Stored($id), '0'))->toBe('string')
        ->and(json_decode(a8Stored($id), true))->toBe(['a', 'b'])
        ->and(str_starts_with(ltrim(a8Stored($id)), '{'))->toBeTrue();

    $updated = a8Send($f, $method, a8Url($f, $id), '{"data":{"title":"x"}}')->assertOk();

    expect(a8Shape((string) $updated->getContent(), 'data.data'))->toBe('object')
        ->and($updated->json('data.data'))->toEqual([0 => 'a', 1 => 'b', 'title' => 'x'])
        ->and(str_starts_with(ltrim(a8Stored($id)), '{'))->toBeTrue();
})->with(['PUT', 'PATCH']);

test('an empty data object is refused on create and on update', function (): void {
    $f = a8Fixture();
    $id = a8Create($f, '{"title":"kept"}');

    a8Send($f, 'POST', a8Url($f), '{"data":{}}')
        ->assertStatus(422)
        ->assertJsonValidationErrors(['data']);
    a8Send($f, 'PUT', a8Url($f, $id), '{"data":{}}')
        ->assertStatus(422)
        ->assertJsonValidationErrors(['data']);

    expect(Record::query()->where('collection_id', $f['collection']->id)->count())->toBe(1)
        ->and(Record::query()->findOrFail($id)->data)->toBe(['title' => 'kept']);
});

/*
|--------------------------------------------------------------------------
| Values that round-trip
|--------------------------------------------------------------------------
*/

test('nulls, booleans, numbers, unicode and nesting round-trip; integers past 64 bits become floats', function (): void {
    $f = a8Fixture();

    $id = a8Create($f, '{"n":null,"t":true,"f":false,"zero":0,"szero":"0","neg":-5,"half":0.5,'
        .'"int53":9007199254740993,"int64":9223372036854775807,"huge":18446744073709551616,'
        .'"uni":"héllo 日本 😀","emoji 😀":"key","nested":{"a":{"b":[1,{"c":null}]}}}');

    $shown = $this->actingAs($f['admin'], 'sanctum')->getJson(a8Url($f, $id))->assertOk();
    $data = $shown->json('data.data');

    expect($data)->toHaveKey('n')
        ->and($data['n'])->toBeNull()
        ->and($data['t'])->toBeTrue()
        ->and($data['f'])->toBeFalse()
        ->and($data['zero'])->toBe(0)
        ->and($data['szero'])->toBe('0')
        ->and($data['neg'])->toBe(-5)
        ->and($data['half'])->toBe(0.5)
        ->and($data['int53'])->toBe(9007199254740993)
        ->and($data['int64'])->toBe(PHP_INT_MAX)
        // PHP decodes an integer past 64 bits as a float: the digits after the 17th
        // significant one are lost before the value is stored.
        ->and($data['huge'])->toBe(1.8446744073709552E+19)
        ->and($data['uni'])->toBe('héllo 日本 😀')
        ->and($data['emoji 😀'])->toBe('key')
        ->and($data['nested'])->toBe(['a' => ['b' => [1, ['c' => null]]]])
        ->and(Record::query()->findOrFail($id)->data)->toEqual($data);
});

test('the request pipeline trims strings and turns empty strings into null (pre-existing)', function (): void {
    $f = a8Fixture();

    $id = a8Create($f, '{"padded":"  x  ","blank":"","inner":{"blank":""}}');

    expect(Record::query()->findOrFail($id)->data)->toEqual(['padded' => 'x', 'blank' => null, 'inner' => ['blank' => null]]);
});

/*
|--------------------------------------------------------------------------
| Update: top-level keys are replaced whole, the rest is left as stored
|--------------------------------------------------------------------------
*/

dataset('a8 replacements', [
    'a sparse map' => ['{"30":"c"}', 'object', [30 => 'c']],
    'a map with keys 0..n-1' => ['{"0":"z"}', 'list', ['z']],
    'an empty object' => ['{}', 'list', []],
    'a list' => ['["p","q"]', 'list', ['p', 'q']],
]);

test('an update replaces each key it names, whole, and leaves every other key as stored', function (string $method, string $sent, string $shape, array $value): void {
    $f = a8Fixture();
    $id = a8Create($f, '{"keep_sparse":{"10":"a","20":"b"},"keep_list":["x","y"],"keep_uni":"日本 😀",'
        .'"keep_null":null,"keep_false":false,"m":{"10":"a","11":"b"}}');

    $updated = a8Send($f, $method, a8Url($f, $id), '{"data":{"m":'.$sent.',"added":null}}')->assertOk();
    $stored = a8Stored($id);

    // The named key is replaced, not merged into: no key of the old map survives.
    expect(a8Shape((string) $updated->getContent(), 'data.data.m'))->toBe($shape)
        ->and(a8Shape($stored, 'm'))->toBe($shape)
        ->and($updated->json('data.data.m'))->toEqual($value)
        ->and($updated->json('data.data'))->toHaveKey('added')
        ->and($updated->json('data.data.added'))->toBeNull();

    // Everything else is written back with the shape and value it had.
    expect(a8Shape($stored, 'keep_sparse'))->toBe('object')
        ->and(a8Shape($stored, 'keep_list'))->toBe('list')
        ->and(Record::query()->findOrFail($id)->data)->toMatchArray([
            'keep_sparse' => [10 => 'a', 20 => 'b'],
            'keep_list' => ['x', 'y'],
            'keep_uni' => '日本 😀',
            'keep_null' => null,
            'keep_false' => false,
        ]);
})->with(['PUT', 'PATCH'])->with('a8 replacements');

/*
|--------------------------------------------------------------------------
| Field ACL: what is left after redaction is encoded as it is
|--------------------------------------------------------------------------
*/

test('a viewer left with only keys 0..n-1 after redaction still receives an object (G1)', function (): void {
    $f = a8Fixture();
    $owner = AppUser::factory()->create(['app_id' => $f['app']->id]);
    $other = AppUser::factory()->create(['app_id' => $f['app']->id]);
    $record = Record::factory()->create([
        'app_id' => $f['app']->id,
        'collection_id' => $f['collection']->id,
        'created_by' => $owner->id,
        'data' => ['secret' => 'A8-HIDDEN', 0 => 'a', 1 => 'b'],
        'acl' => [
            'write' => ['app_users' => [$owner->id]],
            'field_access' => ['hidden_fields' => ['app_users' => [(string) $other->id => ['secret']]]],
        ],
    ]);
    $session = function (AppUser $user) use ($f): array {
        $raw = 'mz_session_'.bin2hex(random_bytes(32));
        AppSession::factory()->create([
            'app_id' => $f['app']->id,
            'app_user_id' => $user->id,
            'token_hash' => AppSession::hashToken($raw),
            'expires_at' => now()->addDay(),
        ]);

        return ['X-Mozia-Session-Token' => $raw];
    };

    $asOther = $this->getJson(a8Url($f, $record->id), $session($other))->assertOk();
    $asOwner = $this->getJson(a8Url($f, $record->id), $session($owner))->assertOk();

    expect(a8Shape((string) $asOther->getContent(), 'data.data'))->toBe('object')
        ->and($asOther->json('data.data'))->toBe(['a', 'b'])
        ->and((string) $asOther->getContent())->not->toContain('A8-HIDDEN')
        ->and(a8Shape((string) $asOwner->getContent(), 'data.data'))->toBe('object')
        ->and($asOwner->json('data.data'))->toEqual(['secret' => 'A8-HIDDEN', 0 => 'a', 1 => 'b']);
});
