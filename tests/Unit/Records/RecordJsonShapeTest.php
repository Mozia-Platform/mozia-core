<?php

use App\Support\Records\RecordJsonShape;

/*
| Stage 2 record JSON shapes (contract 4.11): the pure rules, without a database. The
| engine side -- that every engine stores and returns what these rules produce -- is
| tests/Feature/Database/RecordShapeDifferentialTest.php.
*/

test('keys exactly 0..n-1 in any order become the list, at any depth (G3)', function (array $value, array $canonical) {
    expect(RecordJsonShape::canonical($value))->toBe($canonical);
})->with([
    'in order' => [[0 => 'a', 1 => 'b'], ['a', 'b']],
    'out of order' => [[1 => 'b', 0 => 'a'], ['a', 'b']],
    'nested out of order' => [['m' => [2 => 'c', 0 => 'a', 1 => 'b']], ['m' => ['a', 'b', 'c']]],
    'inside a list' => [[[1 => 'y', 0 => 'x']], [['x', 'y']]],
    'sparse keys stay a map' => [[10 => 'a', 20 => 'b'], [10 => 'a', 20 => 'b']],
    'keys from 1 stay a map' => [[2 => 'b', 1 => 'a'], [2 => 'b', 1 => 'a']],
    'a negative key stays a map' => [[-1 => 'a', 0 => 'b'], [-1 => 'a', 0 => 'b']],
    'string keys stay a map' => [['0' => 'a', 'x' => 'b'], [0 => 'a', 'x' => 'b']],
    'empty' => [[], []],
]);

test('negative zero is stored as zero; other scalars are untouched (G5)', function () {
    $canonical = RecordJsonShape::canonical(['z' => -0.0, 'h' => 0.5, 'f' => 100.0, 'i' => 0, 's' => '-0.0', 'n' => null, 'b' => false]);

    // Core encodes without JSON_PRESERVE_ZERO_FRACTION, as 1.1.2 did: -0.0 would be
    // written "-0" (kept verbatim by MariaDB), 0.0 is written "0" and 100.0 "100" (G5).
    expect(json_encode($canonical))->toBe('{"z":0,"h":0.5,"f":100,"i":0,"s":"-0.0","n":null,"b":false}');
});

test('top-level data encodes as an object, nested values keep their shapes (G1)', function (array $data, string $json) {
    expect(json_encode(RecordJsonShape::object($data)))->toBe($json);
})->with([
    'list-shaped' => [['a', 'b'], '{"0":"a","1":"b"}'],
    'empty' => [[], '{}'],
    'named keys' => [['t' => 'x'], '{"t":"x"}'],
    'nested list kept' => [['m' => ['a'], 'e' => []], '{"m":["a"],"e":[]}'],
]);

test('included is an object whatever the field names; entries carry object data; many stays a list (G2)', function () {
    $entry = fn (int $id, array $data): array => ['id' => $id, 'app_id' => 1, 'data' => $data, 'created_at' => null, 'updated_at' => null];

    $included = [0 => $entry(5, ['a']), 1 => [$entry(6, []), $entry(7, ['k' => 'v'])], 2 => null];

    expect(json_encode(RecordJsonShape::included($included)))->toBe(
        '{"0":{"id":5,"app_id":1,"data":{"0":"a"},"created_at":null,"updated_at":null},'
        .'"1":[{"id":6,"app_id":1,"data":{},"created_at":null,"updated_at":null},'
        .'{"id":7,"app_id":1,"data":{"k":"v"},"created_at":null,"updated_at":null}],'
        .'"2":null}'
    );
});
