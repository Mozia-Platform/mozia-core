<?php

use App\Support\Query\RecordQueryParser;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

uses(TestCase::class);

/*
| R-4c-1: the DB-4c operand rules live in the parser, so the records listing, realtime
| subscribe and DevTools EXPLAIN refuse the same operands with the same 422 (errors.where).
*/

function operandRefusal(array $where): ?string
{
    try {
        (new RecordQueryParser)->parseFromArray($where);
    } catch (ValidationException $e) {
        return $e->errors()['where'][0] ?? null;
    }

    return null;
}

test('a range operand must be a number or a string', function (string $operator, mixed $operand) {
    expect(operandRefusal(['v' => [$operator => $operand]]))->toBe("{$operator} for v requires a number or a string.");
})->with([
    ['$gt', true], ['$gte', false], ['$lt', null], ['$lte', [1, 2]], ['$gt', ['a' => 1]],
]);

test('equality with an array or object is refused, as an operand and as a list element', function (array $where) {
    expect(operandRefusal($where))->toBe('Comparing v with an array or an object is not supported; use $in for a list of values.');
})->with([
    '$eq list' => [['v' => ['$eq' => [1]]]],
    '$ne object' => [['v' => ['$ne' => ['a' => 1]]]],
    '$in element' => [['v' => ['$in' => ['x', [1]]]]],
    '$nin element' => [['v' => ['$nin' => [['a' => 1]]]]],
    'nested in $or' => [['$or' => [['w' => 1], ['v' => ['$eq' => [1]]]]]],
]);

test('the operands the query language does support still parse', function (array $where) {
    expect(operandRefusal($where))->toBeNull();
})->with([
    'numeric range' => [['v' => ['$gt' => 1, '$lte' => 2.5]]],
    'string range' => [['v' => ['$gte' => 'a']]],
    'scalar equality' => [['v' => ['$eq' => true, '$ne' => null]]],
    'shorthand' => [['v' => 'x']],
    'scalar list' => [['v' => ['$in' => ['x', 1, true, null], '$nin' => []]]],
    'timestamp range' => [['created_at' => ['$gt' => '2026-01-01T00:00:00Z']]],
]);
