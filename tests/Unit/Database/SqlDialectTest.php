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

test('capabilities state the D5, D6 and D7 differences and every security path is SQL', function () {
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
        'temporal_type' => 'timestamp',
    ])
        ->and($postgres->securityPathsInSql())->toBeTrue();

    // The security paths and the D3 limit are SQL on the MySQL family since DB-5..DB-8;
    // partitioning and field indexes stay false (D7, D5), and DDL is never transactional.
    // DB-8: the relation references are SQL.
    expect($mysql->toArray())->toBe([
        'partitioning' => false,
        'field_indexes' => false,
        'transactional_ddl' => false,
        'statement_timeout' => true, // DB-5
        'sql_record_acl' => true, // DB-6
        'sql_search' => true, // DB-7
        'sql_relation_references' => true, // DB-8
        'temporal_type' => 'datetime',
    ])
        ->and($mysql->securityPathsInSql())->toBeTrue()
        ->and(array_filter($unsupported->toArray(), fn (bool|string $value): bool => $value === true))->toBe([])
        ->and($unsupported->temporalType)->toBe('timestamp');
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
        ->and($json->textAsNumeric('a'))->toBe("(data->>'a')::numeric");

    $equals = $json->stringEquals('X', 'v');

    expect($equals->sql)->toBe('(X IS NOT NULL AND X = ?)')
        ->and($equals->bindings)->toBe(['v'])
        ->and((new PostgresRegexSql)->matches('E'))->toBe('E ~ ?');
});

test('MySQL-family JSON expressions are unchanged apart from the P2 path quoting', function () {
    $json = new MySqlFamilyJsonSql;
    $a = "json_extract(data, '\$.\"a\"')";

    expect($json->textPath('author.name'))->toBe("json_extract(data, '\$.\"author\".\"name\"')")
        ->and($json->jsonPath('a'))->toBe($a)
        // C1 (4.12, form B): every JSON_TYPE is compared as binary; see SqlDialectJsonTest.
        ->and($json->stringValue('a'))->toBe("(CASE WHEN CAST(JSON_TYPE({$a}) AS BINARY) = 'STRING' THEN JSON_UNQUOTE({$a}) END)")
        ->and($json->booleanValue('a'))->toBe("(CASE WHEN CAST(JSON_TYPE({$a}) AS BINARY) = 'BOOLEAN' THEN CAST(JSON_UNQUOTE({$a}) AS BINARY) END)")
        ->and($json->numericValue('a'))->toBe("(CASE WHEN CAST(JSON_TYPE({$a}) AS BINARY) IN ('INTEGER', 'UNSIGNED INTEGER', 'DOUBLE', 'DECIMAL') THEN CAST(JSON_UNQUOTE({$a}) AS DECIMAL(65,30)) END)")
        ->and($json->isJsonNull('a'))->toBe("(CAST(JSON_TYPE({$a}) AS BINARY) = 'NULL')")
        ->and($json->keyMissing('a'))->toBe("({$a} IS NULL)")
        ->and($json->textIsNull('a'))->toBe("({$a} IS NULL)")
        ->and($json->textAsNumeric('a'))->toBe($a);

    $equals = $json->stringEquals('X', 'v');

    // F-DB4-1: byte equality, one binding (SqlDialectJsonTest).
    expect($equals->sql)->toBe('(X IS NOT NULL AND CAST(X AS BINARY) = CAST(? AS BINARY))')
        ->and($equals->bindings)->toBe(['v'])
        ->and((new MySqlFamilyRegexSql)->matches('E'))->toBe('CONVERT(E USING utf8mb4) COLLATE utf8mb4_bin REGEXP ?'); // C1, form T
});

test('RecordQueryBuilder asks the dialect of the records connection', function (string $driver, string $string, string $missing) {
    expect(recordQuerySql($driver, 'jsonStringExpression', 'a'))->toBe($string)
        ->and(recordQuerySql($driver, 'jsonKeyMissingCheck', 'a'))->toBe($missing)
        ->and(recordQuerySql($driver, 'typedEqualityPredicate', 'a', 'v')[1])->toBe(['v']);
})->with([
    'PostgreSQL' => ['pgsql', "(CASE WHEN jsonb_typeof(data->'a') = 'string' THEN data->>'a' END)", "(data->'a' IS NULL)"],
    'MySQL' => ['mysql', "(CASE WHEN CAST(JSON_TYPE(json_extract(data, '\$.\"a\"')) AS BINARY) = 'STRING' THEN JSON_UNQUOTE(json_extract(data, '\$.\"a\"')) END)", "(json_extract(data, '\$.\"a\"') IS NULL)"],
    'MariaDB' => ['mariadb', "(CASE WHEN CAST(JSON_TYPE(json_extract(data, '\$.\"a\"')) AS BINARY) = 'STRING' THEN JSON_UNQUOTE(json_extract(data, '\$.\"a\"')) END)", "(json_extract(data, '\$.\"a\"') IS NULL)"],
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
    $values = "(CASE CAST(JSON_TYPE({$entry}) AS BINARY) WHEN 'ARRAY' THEN {$entry} WHEN 'OBJECT' THEN COALESCE(JSON_EXTRACT({$entry}, '\$.*'), JSON_ARRAY()) ELSE JSON_ARRAY() END)";
    $value = "JSON_EXTRACT({$values}, CONCAT('\$[', acl_values.i - 1, ']'))";
    $public = "JSON_EXTRACT(acl, '\$.\"read\".\"public\"')";

    $id = $acl->principalIdGrant('acl', 'app_users', 42);
    $role = $acl->roleGrant('acl', 'member');

    expect($acl->unrestrictedRead('acl')->sql)->toBe("(COALESCE(CAST(JSON_TYPE(JSON_EXTRACT(acl, '\$.\"read\"')) AS BINARY), 'NULL') = 'NULL')")
        ->and($acl->publicRead('acl')->sql)->toBe("(CAST(JSON_TYPE({$public}) AS BINARY) = 'BOOLEAN' AND CAST(JSON_UNQUOTE({$public}) AS BINARY) = 'true')")
        ->and($id->sql)->toBe(
            "(EXISTS (SELECT 1 FROM JSON_TABLE({$values}, '\$[*]' COLUMNS (i FOR ORDINALITY)) AS acl_values"
            ." WHERE CAST(JSON_TYPE({$value}) AS BINARY) IN ('INTEGER', 'UNSIGNED INTEGER') AND CAST({$value} AS CHAR) = ?))"
        )
        ->and($id->bindings)->toBe(['42'])
        ->and($role->sql)->toContain("JSON_EXTRACT(acl, '\$.\"read\".\"roles\"')")
        ->and($role->sql)->toContain(" AS BINARY) = 'STRING' AND CAST(JSON_UNQUOTE(")
        ->and($role->sql)->toContain('AS BINARY) = CAST(? AS BINARY)')
        ->and($role->bindings)->toBe(['member']);

    // JSON_CONTAINS and MEMBER OF compare numbers numerically (5.0 would equal 5).
    // Contract 4.12: every JSON_TYPE is compared as binary, and no '[]' text is a result.
    foreach ([$id->sql, $role->sql, $acl->unrestrictedRead('acl')->sql, $acl->publicRead('acl')->sql] as $sql) {
        expect($sql)->not->toContain('JSON_CONTAINS')->and($sql)->not->toContain('MEMBER OF')
            ->and(substr_count($sql, 'JSON_TYPE('))->toBe(substr_count($sql, 'CAST(JSON_TYPE('))
            ->and($sql)->not->toContain("'[]'");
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
| DB-4: query engine on the MySQL family, D4 byte order (PGC-4, PGC-5, PGC-6), P2, Q7, Q9, F-1
|--------------------------------------------------------------------------
*/

describe('DB-4 query engine', function () {
    test('PostgreSQL compares and sorts strings in byte order, and sorts only strings and booleans as text', function () {
        $json = new PostgresJsonSql;

        // [PG-CHANGE D4] PGC-4, and D4a PGC-5 for the sort key.
        expect($json->stringComparisonValue('a'))
            ->toBe("((CASE WHEN jsonb_typeof(data->'a') = 'string' THEN data->>'a' END) COLLATE \"C\")")
            ->and($json->textSortKey('a'))
            ->toBe("((CASE jsonb_typeof(data->'a') WHEN 'string' THEN data->>'a' WHEN 'boolean' THEN data->>'a' END) COLLATE \"C\")")
            ->and($json->textSortKey('author.name'))
            ->toBe("((CASE jsonb_typeof(data->'author'->'name') WHEN 'string' THEN data->'author'->>'name' WHEN 'boolean' THEN data->'author'->>'name' END) COLLATE \"C\")")
            ->and($json->numericOperand())->toBe('?')
            ->and($json->textSortOperand())->toBe('?');
    });

    test('the MySQL family quotes every path member, so digit-leading keys are object keys (P2)', function () {
        $json = new MySqlFamilyJsonSql;

        expect($json->textPath('10'))->toBe("json_extract(data, '\$.\"10\"')")
            ->and($json->textPath('10.a'))->toBe("json_extract(data, '\$.\"10\".\"a\"')")
            ->and($json->textPath('9lives'))->toBe("json_extract(data, '\$.\"9lives\"')")
            ->and($json->jsonPath('meta.0'))->toBe("json_extract(data, '\$.\"meta\".\"0\"')");

        expect(fn () => $json->textPath("a'b"))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $json->textPath('a..b'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $json->textPath('a"b'))->toThrow(InvalidArgumentException::class);
    });

    test('the MySQL family compares and sorts in byte order, cuts the sort key and its operand alike, and binds numbers as DECIMAL', function () {
        $json = new MySqlFamilyJsonSql;
        $a = "json_extract(data, '\$.\"a\"')";

        expect($json->stringComparisonValue('a'))
            ->toBe("CAST((CASE WHEN CAST(JSON_TYPE({$a}) AS BINARY) = 'STRING' THEN JSON_UNQUOTE({$a}) END) AS BINARY)")
            ->and($json->textSortKey('a'))
            ->toBe("LEFT(CAST((CASE CAST(JSON_TYPE({$a}) AS BINARY) WHEN 'STRING' THEN JSON_UNQUOTE({$a}) WHEN 'BOOLEAN' THEN JSON_UNQUOTE({$a}) END) AS BINARY), 1024)")
            ->and($json->textSortOperand())->toBe('LEFT(CAST(? AS BINARY), 1024)')
            ->and($json->numericOperand())->toBe('CAST(? AS DECIMAL(65,30))')
            ->and(MySqlFamilyJsonSql::SORT_KEY_BYTES)->toBe(1024);
    });

    test('every ordering but a declared number is the numeric key then the text key (D4a)', function (string $driver) {
        $collection = new \Modules\Collections\app\Models\Collection(['schema' => ['fields' => [
            ['name' => 'n', 'type' => 'number'],
            ['name' => 'i', 'type' => 'integer'],
            ['name' => 'title', 'type' => 'string'],
            ['name' => 'done', 'type' => 'boolean'],
        ]]]);
        $json = (new DialectResolver)->for(connectionWithDriver($driver))->json();
        $numeric = ['expr' => $json->numericValue('n'), 'numeric' => true, 'operand' => $json->numericOperand()];

        expect(recordQuerySql($driver, 'sortKeys', 'n', $collection))->toBe([$numeric])
            ->and(recordQuerySql($driver, 'sortKeys', 'i', $collection))->toHaveCount(1);

        foreach (['title', 'done', 'undeclared'] as $field) {
            expect(recordQuerySql($driver, 'sortKeys', $field, $collection))->toBe([
                ['expr' => $json->numericValue($field), 'numeric' => true, 'operand' => $json->numericOperand()],
                ['expr' => $json->textSortKey($field), 'numeric' => false, 'operand' => $json->textSortOperand()],
            ]);
        }
    })->with(['pgsql', 'mysql', 'mariadb']);

    test('a cursor value gives each key what that key holds for the same stored value (F-1, D4a)', function () {
        $numeric = ['expr' => 'N', 'numeric' => true, 'operand' => '?'];
        $text = ['expr' => 'T', 'numeric' => false, 'operand' => '?'];

        // F-1: a boolean is 'true'/'false', as the text key holds it, not "1"/"".
        expect(recordQuerySql('pgsql', 'sortKeyValue', $text, true))->toBe('true')
            ->and(recordQuerySql('pgsql', 'sortKeyValue', $text, false))->toBe('false')
            ->and(recordQuerySql('pgsql', 'sortKeyValue', $numeric, true))->toBeNull()
            ->and(recordQuerySql('pgsql', 'sortKeyValue', $text, 'b'))->toBe('b')
            ->and(recordQuerySql('pgsql', 'sortKeyValue', $text, ''))->toBe('')
            ->and(recordQuerySql('pgsql', 'sortKeyValue', $numeric, 'b'))->toBeNull()
            // D4a: a number has the numeric key only; nothing else has either key.
            ->and(recordQuerySql('pgsql', 'sortKeyValue', $numeric, 10))->toBe(10)
            ->and(recordQuerySql('pgsql', 'sortKeyValue', $numeric, 1.5))->toBe(1.5)
            ->and(recordQuerySql('pgsql', 'sortKeyValue', $text, 10))->toBeNull()
            ->and(recordQuerySql('pgsql', 'sortKeyValue', $text, 1.5))->toBeNull()
            ->and(recordQuerySql('pgsql', 'sortKeyValue', $text, null))->toBeNull()
            ->and(recordQuerySql('pgsql', 'sortKeyValue', $numeric, null))->toBeNull();
    });

    test('a numeric operand is bound through numericOperand() in equality (Q9)', function () {
        [$pgSql, $pgBindings] = recordQuerySql('pgsql', 'typedEqualityPredicate', 'a', 0.1);
        [$mySql, $myBindings] = recordQuerySql('mysql', 'typedEqualityPredicate', 'a', 0.1);

        $pgNumeric = (new PostgresJsonSql)->numericValue('a');
        $myNumeric = (new MySqlFamilyJsonSql)->numericValue('a');

        // PostgreSQL is byte-identical to DB-2.
        expect($pgSql)->toBe("({$pgNumeric} IS NOT NULL AND {$pgNumeric} = ?)")
            ->and($pgBindings)->toBe([0.1])
            ->and($mySql)->toBe("({$myNumeric} IS NOT NULL AND {$myNumeric} = CAST(? AS DECIMAL(65,30)))")
            ->and($myBindings)->toBe([0.1]);
    });

    test('a text field index is built on the PostgreSQL sort key under a versioned name (PGC-6)', function () {
        $manager = app(\App\Support\Database\SchemaIndexManager::class);
        $expression = new ReflectionMethod($manager, 'indexExpression');

        // R2-F1b: the text tag sits after the collection id (SchemaIndexManagerTest).
        expect($manager->indexName(5, 'title', 'string'))->toBe('idx_records_c5t_title')
            ->and($manager->indexName(5, 'author.name', 'relation'))
            ->toBe('idx_records_c5th_author_name_'.substr(hash('sha256', 'author.name'), 0, 10))
            ->and($manager->indexName(5, 'price', 'number'))->toBe('idx_records_c5_price')
            ->and($manager->indexName(5, 'qty', 'integer'))->toBe('idx_records_c5_qty')
            ->and($manager->indexName(5, 'done', 'boolean'))->toBe('idx_records_c5_done')
            ->and($manager->indexName(5, 'at', 'date'))->toBe('idx_records_c5_at')
            ->and($manager->indexName(5, 'price'))->toBe('idx_records_c5_price')
            ->and($expression->invoke($manager, 'title', 'string'))->toBe('('.(new PostgresJsonSql)->textSortKey('title').')')
            ->and($expression->invoke($manager, 'price', 'number'))->toBe("((data->>'price')::numeric)");
    });

    test('the analytics day bucket moved behind the dialect unchanged', function () {
        expect((new PostgresJsonSql)->calendarDate('created_at'))->toBe('created_at::date')
            ->and((new MySqlFamilyJsonSql)->calendarDate('created_at'))->toBe('DATE(created_at)');
    });

    test('a NUL character in any query value is refused before SQL (O24)', function () {
        $builder = app(RecordQueryBuilder::class);
        $refuse = new ReflectionMethod($builder, 'refuseNulCharacters');
        $conditions = (new App\Support\Query\RecordQueryParser)
            ->parseFromArray(['$or' => [['a' => 'x'], ['b' => ['$in' => [1, "y\u{0000}"]]]]])->conditions;

        expect(fn () => $refuse->invoke(null, $conditions))
            ->toThrow(Illuminate\Validation\ValidationException::class, RecordQueryBuilder::NUL_IN_WHERE);

        $refuse->invoke(null, (new App\Support\Query\RecordQueryParser)->parseFromArray(['a' => 'x', 'b' => ['$in' => [1, 'y']]])->conditions);
        expect(true)->toBeTrue();
    });
});

/*
| DB-21b (append-only section): record shapes in storage.
*/

test('the top-level list test is a JSON type check on every engine', function () {
    expect((new App\Support\Database\Dialect\Postgres\PostgresRecordShapeSql)->topLevelIsList('"records"."data"'))
        ->toBe("jsonb_typeof(\"records\".\"data\") = 'array'")
        ->and((new App\Support\Database\Dialect\MySql\MySqlFamilyRecordShapeSql)->topLevelIsList('`records`.`data`'))
        ->toBe("CAST(JSON_TYPE(`records`.`data`) AS BINARY) = 'ARRAY'");
});
