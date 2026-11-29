<?php

use App\Support\Database\Dialect\MySql\MySqlFamilyJsonSql;
use App\Support\Database\Dialect\Postgres\PostgresJsonSql;
use App\Support\Query\RecordQueryBuilder;
use Tests\TestCase;

uses(TestCase::class);

/*
| JsonSql follow-ups after DB-4, in their own file (contract rule 4, amended).
|
| F-DB4-1: string equality on the MySQL family compares bytes, as its ordering does (D4), so
| it no longer depends on the connection collation -- MariaDB's JSON_UNQUOTE() takes the
| connection's, which is PAD SPACE and, under a `_ci` default, case- and accent-insensitive.
*/

function jsonSqlRecordQuery(string $driver, string $method, mixed ...$arguments): mixed
{
    config()->set('database.default', $driver);

    $builder = app(RecordQueryBuilder::class);

    return (new ReflectionMethod($builder, $method))->invoke($builder, ...$arguments);
}

test('MySQL-family string equality is byte equality with one binding (F-DB4-1)', function () {
    $equals = (new MySqlFamilyJsonSql)->stringEquals('X', 'John ');

    expect($equals->sql)->toBe('(X IS NOT NULL AND CAST(X AS BINARY) = CAST(? AS BINARY))')
        ->and($equals->bindings)->toBe(['John ']);
});

test('PostgreSQL string equality is unchanged', function () {
    $equals = (new PostgresJsonSql)->stringEquals('X', 'John ');

    expect($equals->sql)->toBe('(X IS NOT NULL AND X = ?)')
        ->and($equals->bindings)->toBe(['John ']);
});

test('$eq, $ne, $in and $nin on a string reach the byte comparison on the MySQL family', function (string $driver) {
    $string = (new MySqlFamilyJsonSql)->stringValue('s');
    $equality = "({$string} IS NOT NULL AND CAST({$string} AS BINARY) = CAST(? AS BINARY))";

    expect(jsonSqlRecordQuery($driver, 'typedEqualityPredicate', 's', 'John'))->toBe([$equality, ['John']])
        ->and(jsonSqlRecordQuery($driver, 'inPredicate', 's', ['John', 'Ann']))
        ->toBe(["({$equality} OR {$equality})", ['John', 'Ann']]);
})->with(['mysql', 'mariadb']);

test('an unsupported driver runs no record query (R2-F3)', function () {
    $connection = Mockery::mock(Illuminate\Database\Connection::class);
    $connection->shouldReceive('getDriverName')->andReturn('sqlite');
    $json = (new App\Support\Database\Dialect\DialectResolver)->for($connection)->json();

    // The MySQL-family SQL is MySQL's; SQLite would read CAST(x AS BINARY) as a number.
    foreach (['textPath', 'stringValue', 'textSortKey', 'stringComparisonValue', 'calendarDate'] as $method) {
        expect(fn () => $json->{$method}('a'))
            ->toThrow(App\Support\Database\Dialect\UnsupportedEngineException::class, 'Record querying is not available');
    }

    expect(fn () => $json->numericOperand())->toThrow(App\Support\Database\Dialect\UnsupportedEngineException::class)
        ->and(fn () => $json->stringEquals('X', 'v'))->toThrow(App\Support\Database\Dialect\UnsupportedEngineException::class);
});

test('PostgreSQL typed string equality is byte-identical to DB-2', function () {
    $string = (new PostgresJsonSql)->stringValue('s');

    expect(jsonSqlRecordQuery('pgsql', 'typedEqualityPredicate', 's', 'John'))
        ->toBe(["({$string} IS NOT NULL AND {$string} = ?)", ['John']]);
});

/*
| C1 (contract 4.12): JSON-function text is utf8mb4_bin and COERCIBLE, so it is never
| compared bare with a literal or a parameter on the MySQL family.
*/

test('every JSON_TYPE in MySQL-family SQL is read as binary, and every compared unquote too (C1, form B)', function () {
    $json = new MySqlFamilyJsonSql;
    $sql = implode("\n", [
        $json->stringValue('a.b'), $json->booleanValue('a'), $json->numericValue('a'),
        $json->isJsonNull('a'), $json->keyMissing('a'), $json->textIsNull('a'),
        $json->stringComparisonValue('a'), $json->textSortKey('a'), $json->stringEquals('X', 'v')->sql,
    ]);

    // Each JSON_TYPE( directly inside CAST(.
    expect(substr_count($sql, 'JSON_TYPE('))->toBe(substr_count($sql, 'CAST(JSON_TYPE('))
        ->and(substr_count($sql, 'JSON_TYPE('))->toBe(6)
        // booleanValue's THEN meets `= ?` in typedEqualityPredicate.
        ->and($json->booleanValue('a'))->toContain("THEN CAST(JSON_UNQUOTE(json_extract(data, '\$.\"a\"')) AS BINARY) END");
});

test('a range operand that is neither a number nor a string is refused before SQL (C1 audit)', function (mixed $operand) {
    $records = Modules\Records\app\Models\Record::query();

    expect(fn () => jsonSqlRecordQuery('mariadb', 'applyJsonCondition', $records, 'v', App\Support\Query\Operators::Gt, $operand))
        ->toThrow(Illuminate\Validation\ValidationException::class, '$gt for v requires a number or a string.');

    expect($records->getQuery()->wheres)->toBe([]);
})->with([
    'true' => [true],
    'false' => [false],
    'null' => [null],
    'list' => [[1, 2]],
    'object' => [['a' => 1]],
]);

test('equality with an array or object is refused before SQL, for $eq, $ne, $in and $nin (C1 audit)', function (string $method, mixed ...$arguments) {
    expect(fn () => jsonSqlRecordQuery('pgsql', $method, ...$arguments))
        ->toThrow(Illuminate\Validation\ValidationException::class, 'Comparing v with an array or an object is not supported');
})->with([
    '$eq' => ['typedEqualityPredicate', 'v', ['a' => 1]],
    '$in element' => ['inPredicate', 'v', ['x', [1, 2]]],
]);
