<?php

use App\Support\Database\Dialect\DialectResolver;
use App\Support\Database\Dialect\Engine;
use App\Support\Database\Dialect\MySql\MySqlFamilyQueryErrorClassifier;
use App\Support\Database\Dialect\MySql\MySqlFamilyRegexSql;
use App\Support\Database\Dialect\MySql\MySqlFamilySessionSql;
use App\Support\Database\Dialect\Postgres\PostgresRegexSql;
use App\Support\Database\Dialect\QueryErrorKind;
use App\Support\Query\Operators;
use App\Support\Query\RecordQueryBuilder;
use App\Support\Query\Regex\PortableRegex;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Modules\Records\app\Models\Record;
use Tests\TestCase;

uses(TestCase::class);

/*
| DB-5: portable $regex (PGC-3), the MySQL-family execution limit and its error codes (D3).
| Its own file under contract rule 4 (amended): new dialect unit tests no longer go in
| SqlDialectTest.php.
*/

function regexConnection(string $driver): Connection
{
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getDriverName')->andReturn($driver);

    return $connection;
}

describe('DB-5 portable regex and limits', function () {
    test('each engine renders the portable pattern to the D3 meaning', function () {
        $regex = PortableRegex::parse('^a.(b|c)[0-9\-]{2,}x*$');

        // [PG-CHANGE D3] PGC-3: only the subset reaches ARE; its defaults are the D3 meaning.
        expect((new PostgresRegexSql)->render($regex))->toBe('^a.(?:b|c)[0-9\-]{2,}x*$')
            ->and((new PostgresRegexSql)->matches('E'))->toBe('E ~ ?')
            ->and((new MySqlFamilyRegexSql)->render($regex))->toBe('(?-imsx)^a(?s:.)(?:b|c)[0-9\-]{2,}x*\z')
            // C1 (4.12): the subject in form T.
            ->and((new MySqlFamilyRegexSql)->matches('E'))->toBe('CONVERT(E USING utf8mb4) COLLATE utf8mb4_bin REGEXP ?')
            ->and($regex->toPcre())->toBe('/^a(?s:.)(?:b|c)[0-9\-]{2,}x*\z/u');
    });

    test('a $regex reads the stored string only and binds the rendering (PGC-3)', function (string $driver) {
        $builder = app(RecordQueryBuilder::class);
        config()->set('database.default', $driver);
        $records = Record::query();

        (new ReflectionMethod($builder, 'applyJsonCondition'))
            ->invoke($builder, $records, 'title', Operators::Regex, '^J.n$');

        $dialect = (new DialectResolver)->for(regexConnection($driver));
        $where = $records->getQuery()->wheres[0];

        expect($where['sql'])->toBe($dialect->regex()->matches($dialect->json()->stringValue('title')))
            ->and($records->getBindings())->toBe([$dialect->regex()->render(PortableRegex::parse('^J.n$'))]);
    })->with(['pgsql', 'mysql', 'mariadb']);

    test('the MySQL family classifies its timeout, regex and lock codes', function (int $code, string $message, ?QueryErrorKind $kind) {
        $error = new QueryException('mysql', 'select 1', [], new PDOException('x'));
        $error->errorInfo = ['HY000', $code, $message];

        expect((new MySqlFamilyQueryErrorClassifier)->classify($error))->toBe($kind);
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

            $session = new MySqlFamilySessionSql($connection, fn (): Engine => $engine);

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

        $session = new MySqlFamilySessionSql($connection, fn (): Engine => Engine::MySql);

        expect($session->withStatementTimeout(250, fn () => 'rows'))->toBe('rows');
    });

    test('a PCRE2 limit MariaDB only warns about is raised as the error the classifier reads (C2)', function () {
        $connection = Mockery::mock(Illuminate\Database\MariaDbConnection::class);
        $connection->shouldReceive('isMaria')->andReturn(true);
        $connection->shouldReceive('getName')->andReturn('mariadb');
        $connection->shouldReceive('selectOne')->once()->with('SHOW COUNT(*) WARNINGS')->andReturn((object) ['@@session.warning_count' => 2]);
        $connection->shouldReceive('select')->once()->with('SHOW WARNINGS')->andReturn([
            (object) ['Level' => 'Warning', 'Code' => 1265, 'Message' => 'Data truncated'],
            (object) ['Level' => 'Warning', 'Code' => 1139, 'Message' => "Regex error 'match limit exceeded'"],
        ]);

        try {
            (new MySqlFamilyRegexSql)->raiseSuppressedFailure($connection);
            $this->fail('the warning was expected to be raised');
        } catch (QueryException $e) {
            expect($e->errorInfo)->toBe(['HY000', 1139, "Regex error 'match limit exceeded'"])
                ->and((new MySqlFamilyQueryErrorClassifier)->classify($e))->toBe(QueryErrorKind::StatementTimeout);
        }
    });

    test('no PCRE2 warning, or a server that raises its own limits, leaves the read alone (C2)', function () {
        $quiet = Mockery::mock(Illuminate\Database\MariaDbConnection::class);
        $quiet->shouldReceive('isMaria')->andReturn(true);
        $quiet->shouldReceive('selectOne')->once()->with('SHOW COUNT(*) WARNINGS')->andReturn((object) ['@@session.warning_count' => 1]);
        $quiet->shouldReceive('select')->once()->with('SHOW WARNINGS')->andReturn([
            (object) ['Level' => 'Note', 'Code' => 1003, 'Message' => 'plan'],
        ]);

        // MySQL's ICU fails the statement itself (3698, 3699): no extra round trip.
        $mysql = Mockery::mock(Illuminate\Database\MySqlConnection::class);
        $mysql->shouldReceive('isMaria')->andReturn(false);
        $mysql->shouldNotReceive('select');
        $mysql->shouldNotReceive('selectOne');

        // PostgreSQL never only warns.
        $postgres = Mockery::mock(Connection::class);
        $postgres->shouldNotReceive('select');

        (new MySqlFamilyRegexSql)->raiseSuppressedFailure($quiet);
        (new MySqlFamilyRegexSql)->raiseSuppressedFailure($mysql);
        (new PostgresRegexSql)->raiseSuppressedFailure($postgres);

        expect(true)->toBeTrue();
    });

    test('warnings MariaDB did not keep are refused like the match limit (max_error_count)', function () {
        $connection = Mockery::mock(Illuminate\Database\MariaDbConnection::class);
        $connection->shouldReceive('isMaria')->andReturn(true);
        $connection->shouldReceive('getName')->andReturn('mariadb');
        // 70 warnings raised, 64 kept, and no 1139 among those kept.
        $connection->shouldReceive('selectOne')->once()->with('SHOW COUNT(*) WARNINGS')->andReturn((object) ['@@session.warning_count' => 70]);
        $connection->shouldReceive('select')->once()->with('SHOW WARNINGS')->andReturn(
            array_fill(0, 64, (object) ['Level' => 'Warning', 'Code' => 1292, 'Message' => 'Truncated incorrect value']),
        );

        try {
            (new MySqlFamilyRegexSql)->raiseSuppressedFailure($connection);
            $this->fail('unkept warnings were expected to refuse the read');
        } catch (QueryException $e) {
            expect($e->errorInfo[1])->toBe(1139)
                ->and($e->errorInfo[2])->toContain('70 warnings, 64 kept')
                ->and((new MySqlFamilyQueryErrorClassifier)->classify($e))->toBe(QueryErrorKind::StatementTimeout);
        }
    });

    test('the MySQL family states the D3 limit once its session concern is in', function () {
        expect((new DialectResolver)->for(regexConnection('mariadb'))->capabilities()->statementTimeout)->toBeTrue()
            ->and((new DialectResolver)->for(regexConnection('mysql'))->capabilities()->statementTimeout)->toBeTrue()
            ->and((new DialectResolver)->for(regexConnection('sqlite'))->capabilities()->statementTimeout)->toBeFalse();
    });
});
