<?php

use App\Models\User;
use App\Realtime\RealtimeRecordEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/*
| Stage 2 record JSON shapes (contract 4.11, G1-G6), on whichever engine the suite runs.
|
| The expectations are written out, not read from the engine, so the same file is the
| golden reference on PostgreSQL, MySQL 8.4 and MariaDB 10.11 / 11.4: every engine must
| give the same shapes, types and values for the same API write. Object key order is
| unspecified (G4: PostgreSQL and MySQL sort keys, MariaDB keeps them as written), so
| trees are compared with object keys sorted. A float is compared by its JSON spelling,
| because -0.0 === 0.0 in PHP. A float with a zero fraction (and -0.0) is written as an
| integer, as in 1.1.2 (G5), so it reads back as one on every engine.
*/

function shapeFixture(): array
{
    $admin = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $admin->id]);
    $app->users()->attach($admin->id, ['role' => 'admin']);
    $collection = Collection::factory()->create(['app_id' => $app->id, 'name' => 'shapes', 'schema' => null]);

    return compact('admin', 'app', 'collection');
}

function shapeSend(array $f, string $method, string $url, string $json): TestResponse
{
    return test()->actingAs($f['admin'], 'sanctum')->call($method, $url, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ], $json);
}

function shapeUrl(array $f, Collection $collection, ?int $id = null): string
{
    $base = "/api/apps/{$f['app']->id}/collections/{$collection->id}/records";

    return $id === null ? $base : "{$base}/{$id}";
}

/**
 * A JSON value as a comparable tree: objects and lists stay apart, object keys sorted,
 * every scalar tagged with its type.
 */
function shapeTree(mixed $node): array
{
    if ($node instanceof stdClass) {
        $members = array_map(shapeTree(...), get_object_vars($node));
        ksort($members, SORT_STRING);

        return ['object' => $members];
    }

    if (is_array($node)) {
        return ['list' => array_map(shapeTree(...), $node)];
    }

    return [get_debug_type($node) => is_float($node) ? json_encode($node) : $node];
}

function shapeTreeAt(string $json, string $path): array
{
    $node = json_decode($json);

    foreach ($path === '' ? [] : explode('.', $path) as $segment) {
        $node = is_array($node) ? $node[(int) $segment] : $node->{$segment};
    }

    return shapeTree($node);
}

dataset('record shapes', [
    'named keys' => ['{"title":"x"}', '{"title":"x"}'],
    'top-level keys 0..n-1 (G1)' => ['{"0":"a","1":"b"}', '{"0":"a","1":"b"}'],
    'top-level list (G1)' => ['["a","b"]', '{"0":"a","1":"b"}'],
    'top-level keys 0..n-1 out of order (G1)' => ['{"1":"b","0":"a"}', '{"0":"a","1":"b"}'],
    'top-level mixed keys' => ['{"0":"a","x":"b"}', '{"0":"a","x":"b"}'],
    'nested keys 0..n-1 (A8)' => ['{"m":{"0":"a","1":"b"}}', '{"m":["a","b"]}'],
    'nested keys 0..n-1 out of order (G3)' => ['{"m":{"1":"b","0":"a"}}', '{"m":["a","b"]}'],
    'nested sparse keys' => ['{"m":{"10":"a","20":"b"}}', '{"m":{"10":"a","20":"b"}}'],
    'nested keys from 1' => ['{"m":{"2":"b","1":"a"}}', '{"m":{"1":"a","2":"b"}}'],
    'nested zero-padded keys' => ['{"m":{"01":"b","00":"a"}}', '{"m":{"00":"a","01":"b"}}'],
    'nested empty object (A8)' => ['{"m":{}}', '{"m":[]}'],
    'nested empty list' => ['{"m":[]}', '{"m":[]}'],
    'keys out of order inside a list (G3)' => ['{"m":[{"1":"y","0":"x"}]}', '{"m":[["x","y"]]}'],
    'scalars (G5)' => [
        '{"z":-0.0,"h":0.5,"f":100.0,"big":1.0e+21,"i":9223372036854775807,"n":null,"t":true,"s":"héllo 😀"}',
        '{"z":0,"h":0.5,"f":100,"big":1.0e+21,"i":9223372036854775807,"n":null,"t":true,"s":"héllo 😀"}',
    ],
]);

test('the write response, every read, the stored column and realtime agree, on every engine', function (string $sent, string $expected) {
    $f = shapeFixture();
    $want = shapeTreeAt($expected, '');

    $created = shapeSend($f, 'POST', shapeUrl($f, $f['collection']), '{"data":'.$sent.'}')->assertCreated();
    $id = (int) $created->json('data.id');
    $shown = $this->actingAs($f['admin'], 'sanctum')->getJson(shapeUrl($f, $f['collection'], $id))->assertOk();
    $listed = $this->actingAs($f['admin'], 'sanctum')->getJson(shapeUrl($f, $f['collection']))->assertOk();
    $stored = (string) DB::table('records')->where('id', $id)->value('data');

    $event = new RealtimeRecordEvent('private-shapes', [
        'type' => 'record.created',
        'record' => ['id' => $id, 'data' => Record::query()->findOrFail($id)->data],
    ], 'sub-shapes');

    expect(shapeTreeAt((string) $created->getContent(), 'data.data'))->toBe($want)
        ->and(shapeTreeAt((string) $shown->getContent(), 'data.data'))->toBe($want)
        ->and(shapeTreeAt((string) $listed->getContent(), 'data.0.data'))->toBe($want)
        ->and(shapeTreeAt($stored, ''))->toBe($want)
        ->and(shapeTreeAt((string) json_encode($event->broadcastWith()), 'record.data'))->toBe($want);
})->with('record shapes');

test('an update keeps G1 and G3: the response equals the next read', function (string $method) {
    $f = shapeFixture();
    $id = (int) shapeSend($f, 'POST', shapeUrl($f, $f['collection']), '{"data":{"keep":{"10":"a"}}}')->assertCreated()->json('data.id');

    $updated = shapeSend($f, $method, shapeUrl($f, $f['collection'], $id), '{"data":{"m":{"1":"b","0":"a"}}}')->assertOk();
    $shown = $this->actingAs($f['admin'], 'sanctum')->getJson(shapeUrl($f, $f['collection'], $id))->assertOk();

    $want = shapeTreeAt('{"keep":{"10":"a"},"m":["a","b"]}', '');

    expect(shapeTreeAt((string) $updated->getContent(), 'data.data'))->toBe($want)
        ->and(shapeTreeAt((string) $shown->getContent(), 'data.data'))->toBe($want);
})->with(['PUT', 'PATCH']);

test('included is an object even when the relation fields are named 0 and 1 (G2, G6)', function () {
    $f = shapeFixture();
    $targets = Collection::factory()->create(['app_id' => $f['app']->id, 'name' => 'targets', 'schema' => null]);
    $refs = Collection::factory()->create([
        'app_id' => $f['app']->id,
        'name' => 'refs',
        'schema' => ['fields' => [
            ['name' => '0', 'type' => 'relation', 'target_collection' => 'targets', 'mode' => 'one'],
            ['name' => '1', 'type' => 'relation', 'target_collection' => 'targets', 'mode' => 'many'],
        ]],
    ]);

    $target = (int) shapeSend($f, 'POST', shapeUrl($f, $targets), '{"data":["t"]}')->assertCreated()->json('data.id');
    $ref = (int) shapeSend($f, 'POST', shapeUrl($f, $refs), '{"data":{"0":'.$target.',"1":['.$target.']}}')->assertCreated()->json('data.id');

    $body = (string) $this->actingAs($f['admin'], 'sanctum')
        ->getJson(shapeUrl($f, $refs, $ref).'?include=0,1')
        ->assertOk()
        ->getContent();

    $included = json_decode($body)->data->included;

    expect($included)->toBeInstanceOf(stdClass::class)
        ->and($included->{'0'})->toBeInstanceOf(stdClass::class)
        ->and($included->{'0'}->data)->toEqual((object) ['0' => 't'])
        ->and($included->{'1'})->toBeArray()
        ->and($included->{'1'}[0]->data)->toEqual((object) ['0' => 't'])
        ->and(shapeTreeAt($body, 'data.data'))->toBe(shapeTreeAt('{"0":'.$target.',"1":['.$target.']}', ''));
});
