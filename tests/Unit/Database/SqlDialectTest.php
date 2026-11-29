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
        'statement_timeout' => true, // DB-5
        'sql_record_acl' => false,
        'sql_search' => false,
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
        ->and($json->stringValue('a'))->toBe("(CASE WHEN JSON_TYPE({$a}) = 'STRING' THEN JSON_UNQUOTE({$a}) END)")
        ->and($json->booleanValue('a'))->toBe("(CASE WHEN JSON_TYPE({$a}) = 'BOOLEAN' THEN JSON_UNQUOTE({$a}) END)")
        ->and($json->numericValue('a'))->toBe("(CASE WHEN JSON_TYPE({$a}) IN ('INTEGER', 'UNSIGNED INTEGER', 'DOUBLE', 'DECIMAL') THEN CAST(JSON_UNQUOTE({$a}) AS DECIMAL(65,30)) END)")
        ->and($json->isJsonNull('a'))->toBe("(JSON_TYPE({$a}) = 'NULL')")
        ->and($json->keyMissing('a'))->toBe("({$a} IS NULL)")
        ->and($json->textIsNull('a'))->toBe("({$a} IS NULL)")
        ->and($json->textAsNumeric('a'))->toBe($a);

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
    'MySQL' => ['mysql', "(CASE WHEN JSON_TYPE(json_extract(data, '\$.\"a\"')) = 'STRING' THEN JSON_UNQUOTE(json_extract(data, '\$.\"a\"')) END)", "(json_extract(data, '\$.\"a\"') IS NULL)"],
    'MariaDB' => ['mariadb', "(CASE WHEN JSON_TYPE(json_extract(data, '\$.\"a\"')) = 'STRING' THEN JSON_UNQUOTE(json_extract(data, '\$.\"a\"')) END)", "(json_extract(data, '\$.\"a\"') IS NULL)"],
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
            ->toBe("CAST((CASE WHEN JSON_TYPE({$a}) = 'STRING' THEN JSON_UNQUOTE({$a}) END) AS BINARY)")
            ->and($json->textSortKey('a'))
            ->toBe("LEFT(CAST((CASE JSON_TYPE({$a}) WHEN 'STRING' THEN JSON_UNQUOTE({$a}) WHEN 'BOOLEAN' THEN JSON_UNQUOTE({$a}) END) AS BINARY), 1024)")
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

        expect($manager->indexName(5, 'title', 'string'))->toBe('idx_records_c5_title_c')
            ->and($manager->indexName(5, 'author.name', 'relation'))->toBe('idx_records_c5_author_name_c')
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
|--------------------------------------------------------------------------
| DB-5: portable $regex (PGC-3), MySQL-family execution limit and error codes (D3)
|--------------------------------------------------------------------------
*/

describe('DB-5 portable regex and limits', function () {
    test('each engine renders the portable pattern to the D3 meaning', function () {
        $regex = App\Support\Query\Regex\PortableRegex::parse('^a.(b|c)[0-9\-]{2,}x*$');

        // [PG-CHANGE D3] PGC-3: only the subset reaches ARE; its defaults are the D3 meaning.
        expect((new PostgresRegexSql)->render($regex))->toBe('^a.(?:b|c)[0-9\-]{2,}x*$')
            ->and((new PostgresRegexSql)->matches('E'))->toBe('E ~ ?')
            ->and((new MySqlFamilyRegexSql)->render($regex))->toBe('(?-imsx)^a(?s:.)(?:b|c)[0-9\-]{2,}x*\z')
            ->and((new MySqlFamilyRegexSql)->matches('E'))->toBe('E REGEXP ?')
            ->and($regex->toPcre())->toBe('/^a(?s:.)(?:b|c)[0-9\-]{2,}x*\z/u');
    });

    test('a $regex reads the stored string only and binds the rendering (PGC-3)', function (string $driver) {
        $builder = app(RecordQueryBuilder::class);
        config()->set('database.default', $driver);
        $records = Modules\Records\app\Models\Record::query();

        (new ReflectionMethod($builder, 'applyJsonCondition'))
            ->invoke($builder, $records, 'title', App\Support\Query\Operators::Regex, '^J.n$');

        $dialect = (new DialectResolver)->for(connectionWithDriver($driver));
        $where = $records->getQuery()->wheres[0];

        expect($where['sql'])->toBe($dialect->regex()->matches($dialect->json()->stringValue('title')))
            ->and($records->getBindings())->toBe([$dialect->regex()->render(App\Support\Query\Regex\PortableRegex::parse('^J.n$'))]);
    })->with(['pgsql', 'mysql', 'mariadb']);

    test('the MySQL family classifies its timeout, regex and lock codes', function (int $code, string $message, ?QueryErrorKind $kind) {
        $error = new QueryException('mysql', 'select 1', [], new PDOException('x'));
        $error->errorInfo = ['HY000', $code, $message];

        expect((new App\Support\Database\Dialect\MySql\MySqlFamilyQueryErrorClassifier)->classify($error))->toBe($kind);
    })->with([
        'MySQL max_execution_time' => [3024, 'maximum statement execution time exceeded', QueryErrorKind::StatementTimeout],
        'MariaDB max_statement_time' => [1969, 'max_statement_time exceeded', QueryErrorKind::StatementTimeout],
        'ICU time limit' => [3699, 'Timeout exceeded in regular expression match.', QueryErrorKind::StatementTimeout],
        'ICU stack limit' => [3698, 'Overflow in the regular expression backtrack stack.', QueryErrorKind::StatementTimeout],
        'ICU syntax' => [3692, 'Syntax error in regular expression', QueryErrorKind::InvalidRegex],
        'PCRE2 match limit' => [1139, "Got error 'match limit exceeded' from regexp", QueryErrorKind::StatementTimeout],
        'PCRE2 syntax' => [1139, "Got error 'missing )' from regexp", QueryErrorKind::InvalidRegex],
        'deadlock' => [1213, 'Deadlock found', QueryErrorKind::Deadlock],
        'lock wait' => [1205, 'Lock wait timeout exceeded', QueryErrorKind::LockWaitTimeout],
        'anything else' => [1062, 'Duplicate entry', null],
    ]);

    test('the MySQL family limit is set, then put back after success and after an error', function (Engine $engine, string $previous, string $set, string $restore) {
        foreach ([false, true] as $fails) {
            $connection = Mockery::mock(Connection::class);
            $variable = $engine === Engine::MariaDb ? 'max_statement_time' : 'max_execution_time';
            $connection->shouldReceive('selectOne')->once()->with("SELECT @@SESSION.{$variable} AS v")->andReturn((object) ['v' => $previous]);
            $connection->shouldReceive('statement')->once()->ordered()->with("SET SESSION {$variable} = {$set}");
            $connection->shouldReceive('statement')->once()->ordered()->with("SET SESSION {$variable} = {$restore}");

            $session = new App\Support\Database\Dialect\MySql\MySqlFamilySessionSql($connection, fn (): Engine => $engine);

            if ($fails) {
                expect(fn () => $session->withStatementTimeout(250, fn () => throw new RuntimeException('timed out')))
                    ->toThrow(RuntimeException::class, 'timed out');
            } else {
                expect($session->withStatementTimeout(250, fn () => 'rows'))->toBe('rows');
            }
        }
    })->with([
        'MySQL' => [Engine::MySql, '0', '250', '0'],
        'MySQL with a server default' => [Engine::MySql, '30000', '250', '30000'],
        'MariaDB' => [Engine::MariaDb, '0.000000', '0.250', '0.000000'],
        'MariaDB with a server default' => [Engine::MariaDb, '12.500000', '0.250', '12.500000'],
    ]);

    test('a limit that cannot be put back drops the connection instead of leaving it set', function () {
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('selectOne')->andReturn((object) ['v' => '0']);
        $connection->shouldReceive('statement')->once()->ordered()->with('SET SESSION max_execution_time = 250');
        $connection->shouldReceive('statement')->once()->ordered()->andThrow(new RuntimeException('gone away'));
        $connection->shouldReceive('disconnect')->once();

        $session = new App\Support\Database\Dialect\MySql\MySqlFamilySessionSql($connection, fn (): Engine => Engine::MySql);

        expect($session->withStatementTimeout(250, fn () => 'rows'))->toBe('rows');
    });

    test('the MySQL family states the D3 limit once its session concern is in', function () {
        expect((new DialectResolver)->for(connectionWithDriver('mariadb'))->capabilities()->statementTimeout)->toBeTrue()
            ->and((new DialectResolver)->for(connectionWithDriver('mysql'))->capabilities()->statementTimeout)->toBeTrue()
            ->and((new DialectResolver)->for(connectionWithDriver('sqlite'))->capabilities()->statementTimeout)->toBeFalse();
    });
});
