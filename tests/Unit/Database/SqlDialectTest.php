<?php

use App\Support\Database\Dialect\DialectResolver;
use App\Support\Database\Dialect\Engine;
use App\Support\Database\Dialect\MySql\MySqlFamilyDialect;
use App\Support\Database\Dialect\MySql\MySqlFamilyJsonSql;
use App\Support\Database\Dialect\MySql\MySqlFamilyRegexSql;
use App\Support\Database\Dialect\MySql\UnsupportedDialect;
use App\Support\Database\Dialect\Postgres\PostgresDialect;
use App\Support\Database\Dialect\Postgres\PostgresJsonSql;
use App\Support\Database\Dialect\Postgres\PostgresQueryErrorClassifier;
use App\Support\Database\Dialect\Postgres\PostgresRegexSql;
use App\Support\Database\Dialect\QueryErrorKind;
use App\Support\Database\Dialect\SqlDialect;
use App\Support\Query\RecordQueryBuilder;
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
    expect($mysql->toArray())->toBe([
        'partitioning' => false,
        'field_indexes' => false,
        'transactional_ddl' => false,
        'statement_timeout' => false,
        'sql_record_acl' => true,
        'sql_search' => true,
        'sql_relation_references' => false,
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
| DB-6: record read ACL (RecordAclSql)
|--------------------------------------------------------------------------
|
| unrestrictedRead, publicRead and principalIdGrant are what RecordReadScope sent to
| PostgreSQL before DB-6, byte for byte. roleGrant is [PG-CHANGE D2]: strict, string only;
| the `OR e.v = 'true'::jsonb` arms and the numeric-slug md5 pre-read are gone.
*/

test('DB-6: PostgreSQL record ACL clauses are the pre-1.2 SQL, roles strict (D2)', function () {
    $acl = new \App\Support\Database\Dialect\Postgres\PostgresRecordAclSql;
    $path = "acl->'read'->'app_users'";
    $roles = "acl->'read'->'roles'";

    $id = $acl->principalIdGrant('acl', 'app_users', 42);
    $role = $acl->roleGrant('acl', '7');

    expect($acl->unrestrictedRead('acl')->sql)->toBe("COALESCE(jsonb_typeof(acl->'read'), 'null') = 'null'")
        ->and($acl->unrestrictedRead('acl')->bindings)->toBe([])
        ->and($acl->publicRead('acl')->sql)->toBe("(acl->'read'->'public') = 'true'::jsonb")
        ->and($id->sql)->toBe(
            "EXISTS (SELECT 1 FROM jsonb_array_elements(CASE WHEN jsonb_typeof({$path}) = 'array' THEN {$path} ELSE '[]'::jsonb END) AS e(v) WHERE jsonb_typeof(e.v) = 'number' AND e.v::text = ?)"
            ." OR EXISTS (SELECT 1 FROM jsonb_each(CASE WHEN jsonb_typeof({$path}) = 'object' THEN {$path} ELSE '{}'::jsonb END) AS e(k, v) WHERE jsonb_typeof(e.v) = 'number' AND e.v::text = ?)"
        )
        ->and($id->bindings)->toBe(['42', '42'])
        ->and($role->sql)->toBe(
            "EXISTS (SELECT 1 FROM jsonb_array_elements(CASE WHEN jsonb_typeof({$roles}) = 'array' THEN {$roles} ELSE '[]'::jsonb END) AS e(v) WHERE jsonb_typeof(e.v) = 'string' AND e.v #>> '{}' = ?)"
            ." OR EXISTS (SELECT 1 FROM jsonb_each(CASE WHEN jsonb_typeof({$roles}) = 'object' THEN {$roles} ELSE '{}'::jsonb END) AS e(k, v) WHERE jsonb_typeof(e.v) = 'string' AND e.v #>> '{}' = ?)"
        )
        ->and($role->bindings)->toBe(['7', '7'])
        ->and($role->sql)->not->toContain("'true'::jsonb")
        ->and($acl->principalIdGrant('acl', 'dashboard_users', 1)->sql)->toContain("acl->'read'->'dashboard_users'");
});

test('DB-6: MySQL-family record ACL clauses', function () {
    $acl = new \App\Support\Database\Dialect\MySql\MySqlFamilyRecordAclSql;
    $entry = "JSON_EXTRACT(acl, '\$.\"read\".\"app_users\"')";
    $values = "(CASE JSON_TYPE({$entry}) WHEN 'ARRAY' THEN {$entry} WHEN 'OBJECT' THEN COALESCE(JSON_EXTRACT({$entry}, '\$.*'), '[]') ELSE '[]' END)";
    $value = "JSON_EXTRACT({$values}, CONCAT('\$[', acl_values.i - 1, ']'))";
    $public = "JSON_EXTRACT(acl, '\$.\"read\".\"public\"')";

    $id = $acl->principalIdGrant('acl', 'app_users', 42);
    $role = $acl->roleGrant('acl', 'member');

    expect($acl->unrestrictedRead('acl')->sql)->toBe("(COALESCE(JSON_TYPE(JSON_EXTRACT(acl, '\$.\"read\"')), 'NULL') = 'NULL')")
        ->and($acl->publicRead('acl')->sql)->toBe("(JSON_TYPE({$public}) = 'BOOLEAN' AND JSON_UNQUOTE({$public}) = 'true')")
        ->and($id->sql)->toBe(
            "(EXISTS (SELECT 1 FROM JSON_TABLE({$values}, '\$[*]' COLUMNS (i FOR ORDINALITY)) AS acl_values"
            ." WHERE JSON_TYPE({$value}) IN ('INTEGER', 'UNSIGNED INTEGER') AND CAST({$value} AS CHAR) = ?))"
        )
        ->and($id->bindings)->toBe(['42'])
        ->and($role->sql)->toContain("JSON_EXTRACT(acl, '\$.\"read\".\"roles\"')")
        ->and($role->sql)->toContain("= 'STRING' AND CAST(JSON_UNQUOTE(")
        ->and($role->sql)->toContain('AS BINARY) = CAST(? AS BINARY)')
        ->and($role->bindings)->toBe(['member']);

    // JSON_CONTAINS and MEMBER OF compare numbers numerically (5.0 would equal 5).
    foreach ([$id->sql, $role->sql] as $sql) {
        expect($sql)->not->toContain('JSON_CONTAINS')->and($sql)->not->toContain('MEMBER OF');
    }
});

test('DB-6: an unknown principal key is refused before it reaches the SQL', function (string $class) {
    expect(fn () => (new $class)->principalIdGrant('acl', "app_users') OR 1=1 --", 1))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'PostgreSQL' => [\App\Support\Database\Dialect\Postgres\PostgresRecordAclSql::class],
    'MySQL family' => [\App\Support\Database\Dialect\MySql\MySqlFamilyRecordAclSql::class],
]);

test('DB-6: the record ACL is SQL on the three supported engines and nowhere else', function () {
    $resolver = new DialectResolver;

    expect($resolver->for(connectionWithDriver('pgsql'))->capabilities()->sqlRecordAcl)->toBeTrue()
        ->and($resolver->for(connectionWithDriver('mysql'))->capabilities()->sqlRecordAcl)->toBeTrue()
        ->and($resolver->for(connectionWithDriver('mariadb'))->capabilities()->sqlRecordAcl)->toBeTrue()
        ->and($resolver->for(connectionWithDriver('sqlite'))->capabilities()->sqlRecordAcl)->toBeFalse()
        ->and($resolver->for(connectionWithDriver('pgsql'))->recordAcl())
        ->not->toBeInstanceOf(\App\Support\Database\Dialect\Contracts\Pending::class);
});

test('DB-6: RecordReadScope refuses an engine without the SQL instead of filtering in PHP', function () {
    $connection = connectionWithDriver('sqlite');
    $builder = Mockery::mock(\Illuminate\Database\Eloquent\Builder::class);
    $builder->shouldReceive('getConnection')->andReturn($connection);
    $builder->shouldNotReceive('where', 'cursor', 'whereIntegerInRaw', 'get');

    $scope = \App\Support\Query\RecordReadScope::resolve(null, new \Modules\Apps\app\Models\App);

    expect(fn () => $scope->apply($builder))
        ->toThrow(\App\Support\Database\Dialect\UnsupportedEngineException::class);
});

test('DB-6: RecordReadScope has no model-evaluated path left', function () {
    $source = file_get_contents(app_path('Support/Query/RecordReadScope.php'));

    expect($source)->not->toContain('cursor()')
        ->and($source)->not->toContain('whereIntegerInRaw')
        ->and($source)->not->toContain('getDriverName')
        ->and($source)->not->toContain('grantingRoleLists');
});

/*
|--------------------------------------------------------------------------
| DB-7: search (SearchSql, D1)
|--------------------------------------------------------------------------
|
| [PG-CHANGE D1] (PGC-1): PostgreSQL matches visible top-level key names and the JSON
| strings under them, no longer data::text. The hidden-entry sources are the A1 SQL.
*/

function db7Pattern(string $term): string
{
    return \App\Support\Database\Dialect\Postgres\PostgresSearchSql::likePattern($term);
}

test('DB-7: the search term is escaped into a literal LIKE pattern', function () {
    expect(db7Pattern('50%_!x'))->toBe('%50!%!_!!x%');
});

test('DB-7: PostgreSQL search clauses (D1)', function () {
    $search = new \App\Support\Database\Dialect\Postgres\PostgresSearchSql;
    $field = "EXISTS (SELECT 1 FROM jsonb_each(CASE WHEN jsonb_typeof(d) = 'object' THEN d ELSE '{}'::jsonb END) AS f(k, v)"
        ." WHERE (lower(f.k) LIKE lower(?::text) ESCAPE '!'"
        ." OR (jsonb_typeof(f.v) = 'string' AND lower(f.v #>> '{}') LIKE lower(?::text) ESCAPE '!')"
        ." OR EXISTS (SELECT 1 FROM jsonb_path_query(f.v, 'strict \$.**{1 to last}', '{}', true) AS s(x)"
        ." WHERE jsonb_typeof(s.x) = 'string' AND lower(s.x #>> '{}') LIKE lower(?::text) ESCAPE '!')))";

    $open = $search->visibleTermMatch('d', 'a', 'Té%', null);
    $forAnn = $search->visibleTermMatch('d', 'a', 'x', \App\Support\Database\Dialect\HiddenFieldSubject::appUser(5));
    $forMember = $search->visibleTermMatch('d', 'a', 'x', \App\Support\Database\Dialect\HiddenFieldSubject::dashboardUser(9, '7'));
    $p = db7Pattern('x');

    expect($search->carriesHiddenFields('a')->sql)->toBe("(a->'field_access'->'hidden_fields') IS NOT NULL")
        ->and($open->sql)->toBe($field)
        ->and($open->bindings)->toBe(array_fill(0, 3, db7Pattern('Té%')))
        ->and($open->sql)->not->toContain('::text ILIKE')
        ->and($forAnn->sql)->toStartWith("(CASE WHEN (a->'field_access'->'hidden_fields') IS NOT NULL THEN COALESCE((SELECT CASE WHEN h.poisoned THEN false ELSE ")
        ->and($forAnn->sql)->toContain('f.k <> ALL (h.names) AND ')
        ->and($forAnn->sql)->toContain("a->'field_access'->'hidden_fields'->'app_users'->(?::text)")
        ->and($forAnn->sql)->toContain("a->'field_access'->'hidden_fields'->'users'->(?::int)")
        ->and($forAnn->sql)->toEndWith(" ELSE {$field} END)")
        ->and($forAnn->bindings)->toBe([$p, $p, $p, '5', 5, '5', 5, $p, $p, $p])
        ->and($forMember->bindings)->toBe([$p, $p, $p, '9', 9, '9', 9, '7', 7, $p, $p, $p])
        ->and($search->visibleTermMatch('d', 'a', 'x', \App\Support\Database\Dialect\HiddenFieldSubject::publicKey())->sql)
        ->toContain("'strict \$.**{3}'");
});

test('DB-7: MySQL-family search clauses pick the collation by engine and bind only the term', function () {
    $mysql = new \App\Support\Database\Dialect\MySql\MySqlFamilySearchSql(fn () => \App\Support\Database\Dialect\Engine::MySql);
    $maria = new \App\Support\Database\Dialect\MySql\MySqlFamilySearchSql(fn () => \App\Support\Database\Dialect\Engine::MariaDb);
    $member = \App\Support\Database\Dialect\HiddenFieldSubject::dashboardUser(9, "x' OR 1=1 -- ");

    $open = $mysql->visibleTermMatch('d', 'a', 'Té', null);
    $hidden = $maria->visibleTermMatch('d', 'a', 'Té', $member);

    expect($mysql->carriesHiddenFields('a')->sql)->toBe("(JSON_EXTRACT(a, '\$.\"field_access\".\"hidden_fields\"') IS NOT NULL)")
        ->and($open->sql)->toContain('JSON_KEYS(d)')
        ->and($open->sql)->toContain("JSON_SEARCH(JSON_EXTRACT(d, CONCAT('\$.', JSON_QUOTE(")
        ->and($open->sql)->toContain('COLLATE utf8mb4_0900_as_ci')
        ->and($open->sql)->not->toContain('uca1400')
        ->and($open->bindings)->toBe([db7Pattern('Té'), db7Pattern('Té')])
        ->and($hidden->sql)->toContain('COLLATE utf8mb4_uca1400_as_ci')
        ->and($hidden->sql)->not->toContain('0900')
        ->and($hidden->bindings)->toBe(array_fill(0, 4, db7Pattern('Té')))
        // The slug reaches the SQL as a hex literal only.
        ->and($hidden->sql)->toContain("X'".bin2hex("x' OR 1=1 -- ")."'")
        ->and($hidden->sql)->not->toContain('1=1')
        ->and($hidden->sql)->not->toContain(' LIKE \'%');
});

test('DB-7: search is SQL on the three supported engines and nowhere else', function () {
    $resolver = new DialectResolver;

    expect($resolver->for(connectionWithDriver('pgsql'))->capabilities()->sqlSearch)->toBeTrue()
        ->and($resolver->for(connectionWithDriver('mysql'))->capabilities()->sqlSearch)->toBeTrue()
        ->and($resolver->for(connectionWithDriver('mariadb'))->capabilities()->sqlSearch)->toBeTrue()
        ->and($resolver->for(connectionWithDriver('sqlite'))->capabilities()->sqlSearch)->toBeFalse()
        ->and($resolver->for(connectionWithDriver('pgsql'))->search())
        ->not->toBeInstanceOf(\App\Support\Database\Dialect\Contracts\Pending::class);
});

test('DB-7: building the MySQL-family search SQL is what asks for the engine', function () {
    $connection = connectionWithDriver('mysql', MySqlConnection::class);
    $connection->shouldReceive('isMaria')->once()->andReturn(true);

    $dialect = (new DialectResolver)->for($connection);
    $dialect->capabilities();
    $search = $dialect->search();

    expect($search->visibleTermMatch('d', 'a', 'x', null)->sql)->toContain('uca1400');
});

test('DB-7: search and the field-visibility gate have no driver check or PHP membership path left', function () {
    $search = file_get_contents(base_path('plugins/search/SearchService.php'));
    $visibility = file_get_contents(app_path('Support/Security/FieldVisibility.php'));

    foreach (['getDriverName', 'cursor()', 'whereIntegerInRaw', 'translatesToSql', 'termIsVisibleIn'] as $needle) {
        expect($search)->not->toContain($needle);
    }

    expect($visibility)->not->toContain('getDriverName');
});
