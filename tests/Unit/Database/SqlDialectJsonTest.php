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

test('PostgreSQL typed string equality is byte-identical to DB-2', function () {
    $string = (new PostgresJsonSql)->stringValue('s');

    expect(jsonSqlRecordQuery('pgsql', 'typedEqualityPredicate', 's', 'John'))
        ->toBe(["({$string} IS NOT NULL AND {$string} = ?)", ['John']]);
});
