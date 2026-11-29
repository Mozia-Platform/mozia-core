<?php

use App\Support\Database\Dialect\Contracts\Pending;
use App\Support\Database\Dialect\DialectResolver;
use App\Support\Database\Dialect\Engine;
use App\Support\Database\Dialect\MySql\MySqlFamilyDialect;
use App\Support\Database\Dialect\MySql\MySqlFamilyJsonSql;
use App\Support\Database\Dialect\MySql\MySqlFamilyLockingSql;
use App\Support\Database\Dialect\MySql\MySqlFamilyRegexSql;
use App\Support\Database\Dialect\MySql\MySqlFamilyRelationReferenceSql;
use App\Support\Database\Dialect\MySql\UnsupportedDialect;
use App\Support\Database\Dialect\Postgres\PostgresDialect;
use App\Support\Database\Dialect\Postgres\PostgresJsonSql;
use App\Support\Database\Dialect\Postgres\PostgresLockingSql;
use App\Support\Database\Dialect\Postgres\PostgresQueryErrorClassifier;
use App\Support\Database\Dialect\Postgres\PostgresRegexSql;
use App\Support\Database\Dialect\Postgres\PostgresRelationReferenceSql;
use App\Support\Database\Dialect\QueryErrorKind;
use App\Support\Database\Dialect\SqlDialect;
use App\Support\Query\RecordQueryBuilder;
use App\Support\Schema\LegacyRelationDeleteRules;
use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class);

/*
| DB-2 moved the engine-specific SQL out of RecordQueryBuilder without changing a byte of
| it. The expected strings below are what the builder produced before the move, for
| PostgreSQL and for every other driver; a later task that changes one on purpose (D3, D4,
| P2, P4) updates the string here and names the decision in its commit.
*/

function connectionWithDriver(string $driver, string $class = Connection::class): Connection
{
    $connection = Mockery::mock($class);
    $connection->shouldReceive('getDriverName')->andReturn($driver);

    return $connection;
}

/**
 * The builder's own helper, on a connection of $driver, without opening it.
 */
function recordQuerySql(string $driver, string $method, mixed ...$arguments): mixed
{
    config()->set('database.default', $driver);

    $builder = app(RecordQueryBuilder::class);
    $helper = new ReflectionMethod($builder, $method);

    return $helper->invoke($builder, ...$arguments);
}

test('the resolver picks the dialect by driver without running a query', function () {
    $resolver = new DialectResolver;

    expect($resolver->for(connectionWithDriver('pgsql')))->toBeInstanceOf(PostgresDialect::class)
        ->and($resolver->for(connectionWithDriver('mysql')))->toBeInstanceOf(MySqlFamilyDialect::class)
        ->and($resolver->for(connectionWithDriver('mariadb'))->engine())->toBe(Engine::MariaDb)
        ->and($resolver->for(connectionWithDriver('sqlite')))->toBeInstanceOf(UnsupportedDialect::class)
        ->and($resolver->for(connectionWithDriver('sqlite'))->engine())->toBe(Engine::Unsupported);
});

test('the resolver keeps one dialect per connection object', function () {
    $resolver = new DialectResolver;
    $connection = connectionWithDriver('pgsql');

    expect($resolver->for($connection))->toBe($resolver->for($connection))
        ->and($resolver->for(connectionWithDriver('pgsql')))->not->toBe($resolver->for($connection));
});

test('on the mysql driver MariaDB is told apart only when the engine is asked for', function () {
    $connection = connectionWithDriver('mysql', MySqlConnection::class);
    $connection->shouldReceive('isMaria')->once()->andReturn(true);

    $dialect = (new DialectResolver)->for($connection);
    $dialect->capabilities();
    $dialect->json()->textPath('a');

    expect($dialect->engine())->toBe(Engine::MariaDb)
        ->and($dialect->engine())->toBe(Engine::MariaDb);
});

test('a MySQL server on the mysql driver is MySQL', function () {
    $connection = connectionWithDriver('mysql', MySqlConnection::class);
    $connection->shouldReceive('isMaria')->andReturn(false);

    expect((new DialectResolver)->for($connection)->engine())->toBe(Engine::MySql);
});

test('capabilities state the D5 and D7 differences and the security paths still to land', function () {
    $postgres = (new DialectResolver)->for(connectionWithDriver('pgsql'))->capabilities();
    $mysql = (new DialectResolver)->for(connectionWithDriver('mariadb'))->capabilities();
    $unsupported = (new DialectResolver)->for(connectionWithDriver('sqlite'))->capabilities();

    expect($postgres->toArray())->toBe([
        'partitioning' => true,
        'field_indexes' => true,
        'transactional_ddl' => true,
        'statement_timeout' => true,
        'sql_record_acl' => true,
        'sql_search' => true,
        'sql_relation_references' => true,
    ])
        ->and($postgres->securityPathsInSql())->toBeTrue();

    // Each `false` below that is a security path or the D3 limit flips to true in the task
    // that implements it (DB-5..DB-8); partitioning and field indexes stay false (D7, D5).
    // DB-8: the relation references are SQL.
    expect($mysql->toArray())->toBe([
        'partitioning' => false,
        'field_indexes' => false,
        'transactional_ddl' => false,
        'statement_timeout' => false,
        'sql_record_acl' => false,
        'sql_search' => false,
        'sql_relation_references' => true,
    ])
        ->and($mysql->securityPathsInSql())->toBeFalse()
        ->and(array_filter($unsupported->toArray()))->toBe([]);
});

test('PostgreSQL JSON expressions are unchanged', function () {
    $json = new PostgresJsonSql;

    expect($json->textPath('a'))->toBe("data->>'a'")
        ->and($json->textPath('author.name'))->toBe("data->'author'->>'name'")
        ->and($json->textPath('a.b.c'))->toBe("data->'a'->'b'->>'c'")
        ->and($json->jsonPath('author.name'))->toBe("data->'author'->'name'")
        ->and($json->stringValue('a'))->toBe("(CASE WHEN jsonb_typeof(data->'a') = 'string' THEN data->>'a' END)")
        ->and($json->booleanValue('a'))->toBe("(CASE WHEN jsonb_typeof(data->'a') = 'boolean' THEN data->>'a' END)")
        ->and($json->numericValue('a'))->toBe("(CASE WHEN jsonb_typeof(data->'a') = 'number' THEN (data->>'a')::numeric END)")
        ->and($json->isJsonNull('a'))->toBe("(jsonb_typeof(data->'a') = 'null')")
        ->and($json->keyMissing('a'))->toBe("(data->'a' IS NULL)")
        ->and($json->textIsNull('a'))->toBe("(data->>'a' IS NULL)")
        ->and($json->textAsNumeric('a'))->toBe("(data->>'a')::numeric")
        ->and($json->stringComparisonValue('a'))->toBe($json->stringValue('a'))
        ->and($json->textSortKey('a'))->toBe("data->>'a'");

    $equals = $json->stringEquals('X', 'v');

    expect($equals->sql)->toBe('(X IS NOT NULL AND X = ?)')
        ->and($equals->bindings)->toBe(['v'])
        ->and((new PostgresRegexSql)->matches('E'))->toBe('E ~ ?');
});

test('MySQL-family JSON expressions are unchanged', function () {
    $json = new MySqlFamilyJsonSql;
    $a = "json_extract(data, '\$.a')";

    expect($json->textPath('author.name'))->toBe("json_extract(data, '\$.author.name')")
        ->and($json->jsonPath('a'))->toBe($a)
        ->and($json->stringValue('a'))->toBe("(CASE WHEN JSON_TYPE({$a}) = 'STRING' THEN JSON_UNQUOTE({$a}) END)")
        ->and($json->booleanValue('a'))->toBe("(CASE WHEN JSON_TYPE({$a}) = 'BOOLEAN' THEN JSON_UNQUOTE({$a}) END)")
        ->and($json->numericValue('a'))->toBe("(CASE WHEN JSON_TYPE({$a}) IN ('INTEGER', 'UNSIGNED INTEGER', 'DOUBLE', 'DECIMAL') THEN CAST(JSON_UNQUOTE({$a}) AS DECIMAL(65,30)) END)")
        ->and($json->isJsonNull('a'))->toBe("(JSON_TYPE({$a}) = 'NULL')")
        ->and($json->keyMissing('a'))->toBe("({$a} IS NULL)")
        ->and($json->textIsNull('a'))->toBe("({$a} IS NULL)")
        ->and($json->textAsNumeric('a'))->toBe($a)
        ->and($json->textSortKey('a'))->toBe($a);

    $equals = $json->stringEquals('X', 'v');

    expect($equals->sql)->toBe('(X IS NOT NULL AND X = ? AND CHAR_LENGTH(X) = CHAR_LENGTH(?))')
        ->and($equals->bindings)->toBe(['v', 'v'])
        ->and((new MySqlFamilyRegexSql)->matches('E'))->toBe('E REGEXP ?');
});

test('RecordQueryBuilder asks the dialect of the records connection', function (string $driver, string $string, string $missing) {
    expect(recordQuerySql($driver, 'jsonStringExpression', 'a'))->toBe($string)
        ->and(recordQuerySql($driver, 'jsonKeyMissingCheck', 'a'))->toBe($missing)
        ->and(recordQuerySql($driver, 'typedEqualityPredicate', 'a', 'v')[1])->toBe($driver === 'pgsql' ? ['v'] : ['v', 'v']);
})->with([
    'PostgreSQL' => ['pgsql', "(CASE WHEN jsonb_typeof(data->'a') = 'string' THEN data->>'a' END)", "(data->'a' IS NULL)"],
    'MySQL' => ['mysql', "(CASE WHEN JSON_TYPE(json_extract(data, '\$.a')) = 'STRING' THEN JSON_UNQUOTE(json_extract(data, '\$.a')) END)", "(json_extract(data, '\$.a') IS NULL)"],
    'MariaDB' => ['mariadb', "(CASE WHEN JSON_TYPE(json_extract(data, '\$.a')) = 'STRING' THEN JSON_UNQUOTE(json_extract(data, '\$.a')) END)", "(json_extract(data, '\$.a') IS NULL)"],
]);

test('PostgreSQL error codes keep their meaning', function (string $sqlState, ?QueryErrorKind $kind) {
    $error = new QueryException('pgsql', 'select 1', [], new PDOException('x', 0));
    (new ReflectionProperty($error, 'code'))->setValue($error, $sqlState);

    expect((new PostgresQueryErrorClassifier)->classify($error))->toBe($kind);
})->with([
    'statement timeout' => ['57014', QueryErrorKind::StatementTimeout],
    'invalid regular expression' => ['2201B', QueryErrorKind::InvalidRegex],
    'deadlock' => ['40P01', QueryErrorKind::Deadlock],
    'lock timeout' => ['55P03', QueryErrorKind::LockWaitTimeout],
    'anything else' => ['23505', null],
]);

test('the resolver is a container singleton', function () {
    expect(app(DialectResolver::class))->toBe(app(DialectResolver::class))
        ->and(app(DialectResolver::class)->for(DB::connection('pgsql')))->toBeInstanceOf(SqlDialect::class);
});

/*
|--------------------------------------------------------------------------
| DB-8: relation references and locks
|--------------------------------------------------------------------------
|
| PostgreSQL's reference SQL moved out of LegacyRelationDeleteRules without changing a
| byte: the strings below are what that class built before the move. The MySQL family's
| SQL is new; its bindings are pinned in order, since a slip there would test the wrong
| value without failing to parse.
*/

const DB8_DATA = '"records"."data"';

const DB8_PG_IDS = "FROM jsonb_array_elements(CASE WHEN jsonb_typeof(\"records\".\"data\" -> CAST(? AS text)) = 'array' THEN \"records\".\"data\" -> CAST(? AS text) ELSE jsonb_build_array(\"records\".\"data\" -> CAST(? AS text)) END) AS rel(e) "
    ."CROSS JOIN LATERAL (SELECT CASE jsonb_typeof(rel.e) WHEN 'number' THEN trunc(CAST(rel.e #>> '{}' AS numeric)) "
    ."WHEN 'string' THEN CASE WHEN (rel.e #>> '{}') ~ CAST(? AS text) THEN trunc(CAST(rel.e #>> '{}' AS numeric)) END END AS n) AS ids";

test('the PostgreSQL reference and lock concerns are real SQL, not Pending', function () {
    $dialect = (new DialectResolver)->for(connectionWithDriver('pgsql'));

    expect($dialect->relations())->toBeInstanceOf(PostgresRelationReferenceSql::class)
        ->not->toBeInstanceOf(Pending::class)
        ->and($dialect->locks())->toBeInstanceOf(PostgresLockingSql::class)
        ->not->toBeInstanceOf(Pending::class);
});

test('PostgreSQL reference SQL is unchanged by the move', function () {
    $pattern = LegacyRelationDeleteRules::NUMERIC_STRING_PATTERN;
    $relations = new PostgresRelationReferenceSql;

    $byId = $relations->referencesId(DB8_DATA, 'customer', 42);
    $live = $relations->referencesLiveRecordIn(DB8_DATA, 'customer', 7, 9);

    expect($byId->sql)->toBe('EXISTS (SELECT 1 '.DB8_PG_IDS.' WHERE ids.n = CAST(? AS numeric))')
        ->and($byId->bindings)->toBe(['customer', 'customer', 'customer', $pattern, 42])
        ->and($live->sql)->toBe('EXISTS (SELECT 1 '.DB8_PG_IDS.' WHERE EXISTS ('
            .'SELECT 1 FROM records AS t WHERE t.app_id = ? AND t.collection_id = ? AND t.deleted_at IS NULL '
            .'AND t.id = CASE WHEN ids.n >= 1 AND ids.n <= 9223372036854775807 THEN CAST(ids.n AS bigint) END))')
        ->and($live->bindings)->toBe(['customer', 'customer', 'customer', $pattern, 7, 9]);
});

test('the MySQL-family reference and lock concerns are real SQL, not Pending', function (string $driver) {
    $dialect = (new DialectResolver)->for(connectionWithDriver($driver));

    expect($dialect->relations())->toBeInstanceOf(MySqlFamilyRelationReferenceSql::class)
        ->not->toBeInstanceOf(Pending::class)
        ->and($dialect->locks())->toBeInstanceOf(MySqlFamilyLockingSql::class)
        ->not->toBeInstanceOf(Pending::class);
})->with(['mysql', 'mariadb']);

test('the MySQL family reads the numeric-string pattern with PHP\'s whitespace, not Unicode\'s', function () {
    expect(MySqlFamilyRelationReferenceSql::numericStringPattern())
        ->toBe('^[ \t\n\r\x0B\f]*\+?([0-9]+(\.[0-9]*)?|\.[0-9]+)([eE][+-]?0*[0-9]{1,4})?[ \t\n\r\x0B\f]*$')
        ->not->toContain('\s');
});

test('the MySQL family quotes the field as one JSON path member', function (string $field, string $path) {
    expect(MySqlFamilyRelationReferenceSql::memberPath($field))->toBe($path);
})->with([
    ['customer', '$."customer"'],
    ['a.b', '$."a.b"'],
    ['10', '$."10"'],
    ['say "hi"', '$."say \"hi\""'],
    ['é', '$."é"'],
]);

test('MySQL-family reference SQL reads scalars and lists, with every binding in place', function () {
    $relations = new MySqlFamilyRelationReferenceSql;
    $path = '$."customer"';
    $pattern = MySqlFamilyRelationReferenceSql::numericStringPattern();
    $number = [$path, $path, $path, $path, $pattern, $path];

    $byId = $relations->referencesId('`records`.`data`', 'customer', 42);
    $live = $relations->referencesLiveRecordIn('`records`.`data`', 'customer', 7, 9);

    expect($byId->bindings)->toBe([...$number, 42, $path, $path, ...$number, 42])
        ->and(substr_count($byId->sql, '?'))->toBe(count($byId->bindings))
        ->and($byId->sql)->toContain("JSON_TABLE(CASE WHEN JSON_TYPE(JSON_EXTRACT(`records`.`data`, ?)) = 'ARRAY'")
        ->toContain("'\$[*]' COLUMNS (i FOR ORDINALITY)) AS g")
        ->toContain('TRUNCATE(CAST(JSON_UNQUOTE(')
        ->toContain('REGEXP ?')
        ->and($live->bindings)->toBe([...$number, 7, 9, $path, $path, ...$number, 7, 9])
        ->and(substr_count($live->sql, '?'))->toBe(count($live->bindings))
        ->and($live->sql)->toContain('IN (SELECT t.id FROM records AS t WHERE t.app_id = ? AND t.collection_id = ? AND t.deleted_at IS NULL)');
});

test('the application lock is PostgreSQL\'s advisory lock and the MySQL family\'s GET_LOCK', function () {
    $postgres = Mockery::mock(Connection::class);
    $postgres->shouldReceive('selectOne')->once()->with('SELECT pg_try_advisory_lock(?) AS locked', [7430150001])->andReturn((object) ['locked' => true]);
    $postgres->shouldReceive('selectOne')->once()->with('SELECT pg_advisory_unlock(?)', [7430150001])->andReturn((object) []);

    $mysql = Mockery::mock(Connection::class);
    $mysql->shouldReceive('selectOne')->once()->with('SELECT GET_LOCK(?, 0) AS locked', ['mozia:bootstrap-admin'])->andReturn((object) ['locked' => 0]);
    $mysql->shouldReceive('selectOne')->once()->with('SELECT RELEASE_LOCK(?)', ['mozia:bootstrap-admin'])->andReturn((object) []);

    $pgLocks = new PostgresLockingSql;
    $myLocks = new MySqlFamilyLockingSql;

    expect($pgLocks->tryApplicationLock($postgres, 7430150001, 'mozia:bootstrap-admin'))->toBeTrue()
        ->and($myLocks->tryApplicationLock($mysql, 7430150001, 'mozia:bootstrap-admin'))->toBeFalse();

    $pgLocks->releaseApplicationLock($postgres, 7430150001, 'mozia:bootstrap-admin');
    $myLocks->releaseApplicationLock($mysql, 7430150001, 'mozia:bootstrap-admin');
});
