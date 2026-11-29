<?php

use App\Support\Database\Dialect\Contracts\Pending;
use App\Support\Database\Dialect\DialectResolver;
use App\Support\Database\Dialect\Engine;
use App\Support\Database\Dialect\HiddenFieldSubject;
use App\Support\Database\Dialect\MySql\MySqlFamilySearchSql;
use App\Support\Database\Dialect\Postgres\PostgresSearchSql;
use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use Tests\TestCase;

uses(TestCase::class);

/**
 * A connection mock of $driver that is never opened.
 */
function searchSqlConnection(string $driver, string $class = Connection::class): Connection
{
    $connection = Mockery::mock($class);
    $connection->shouldReceive('getDriverName')->andReturn($driver);

    return $connection;
}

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
    return PostgresSearchSql::likePattern($term);
}

test('DB-7: the search term is escaped into a literal LIKE pattern', function () {
    expect(db7Pattern('50%_!x'))->toBe('%50!%!_!!x%');
});

test('DB-7: PostgreSQL search clauses (D1)', function () {
    $search = new PostgresSearchSql;
    $field = "EXISTS (SELECT 1 FROM jsonb_each(CASE WHEN jsonb_typeof(d) = 'object' THEN d ELSE '{}'::jsonb END) AS f(k, v)"
        ." WHERE (lower(f.k) LIKE lower(?::text) ESCAPE '!'"
        ." OR (jsonb_typeof(f.v) = 'string' AND lower(f.v #>> '{}') LIKE lower(?::text) ESCAPE '!')"
        ." OR EXISTS (SELECT 1 FROM jsonb_path_query(f.v, 'strict \$.**{1 to last}', '{}', true) AS s(x)"
        ." WHERE jsonb_typeof(s.x) = 'string' AND lower(s.x #>> '{}') LIKE lower(?::text) ESCAPE '!')))";

    $open = $search->visibleTermMatch('d', 'a', 'Té%', null);
    $forAnn = $search->visibleTermMatch('d', 'a', 'x', HiddenFieldSubject::appUser(5));
    $forMember = $search->visibleTermMatch('d', 'a', 'x', HiddenFieldSubject::dashboardUser(9, '7'));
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
        ->and($search->visibleTermMatch('d', 'a', 'x', HiddenFieldSubject::publicKey())->sql)
        ->toContain("'strict \$.**{3}'");
});

test('DB-7: MySQL-family search clauses pick the collation by engine and bind only the term', function () {
    $mysql = new MySqlFamilySearchSql(fn () => Engine::MySql);
    $maria = new MySqlFamilySearchSql(fn () => Engine::MariaDb);
    $member = HiddenFieldSubject::dashboardUser(9, "x' OR 1=1 -- ");

    $open = $mysql->visibleTermMatch('d', 'a', 'Té', null);
    $hidden = $maria->visibleTermMatch('d', 'a', 'Té', $member);

    expect($mysql->carriesHiddenFields('a')->sql)->toBe("(JSON_EXTRACT(a, '\$.\"field_access\".\"hidden_fields\"') IS NOT NULL)")
        ->and($open->sql)->toContain('JSON_KEYS(d)')
        ->and($open->sql)->toContain("JSON_SEARCH(JSON_EXTRACT(d, CONCAT('\$.', CONVERT(JSON_QUOTE(")
        ->and($open->sql)->toContain(' USING utf8mb4) COLLATE utf8mb4_bin))')
        ->and($open->sql)->toContain('COALESCE(JSON_KEYS(d), JSON_ARRAY())')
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

    // Contract 4.12: every JSON_TYPE is compared as binary, no '[]' text is a JSON constant,
    // the role path is built from converted text, and the key that meets LIKE stays bare.
    foreach ([$open->sql, $hidden->sql, $maria->visibleTermMatch('d', 'a', 'x', HiddenFieldSubject::publicKey())->sql] as $sql) {
        expect(substr_count($sql, 'JSON_TYPE('))->toBe(substr_count($sql, 'CAST(JSON_TYPE('))
            ->and($sql)->not->toContain("'[]'")
            ->and($sql)->toContain("JSON_UNQUOTE(JSON_EXTRACT(COALESCE(JSON_KEYS(d), JSON_ARRAY()), CONCAT('\$[', search_keys.i - 1, ']'))) LIKE ? COLLATE ");
    }

    expect($hidden->sql)->toContain(' USING utf8mb4)) USING utf8mb4) COLLATE utf8mb4_bin))')
        ->and($hidden->sql)->toContain('SUBSTRING_INDEX(CAST(JSON_UNQUOTE(');
});

test('DB-7: search is SQL on the three supported engines and nowhere else', function () {
    $resolver = new DialectResolver;

    expect($resolver->for(searchSqlConnection('pgsql'))->capabilities()->sqlSearch)->toBeTrue()
        ->and($resolver->for(searchSqlConnection('mysql'))->capabilities()->sqlSearch)->toBeTrue()
        ->and($resolver->for(searchSqlConnection('mariadb'))->capabilities()->sqlSearch)->toBeTrue()
        ->and($resolver->for(searchSqlConnection('sqlite'))->capabilities()->sqlSearch)->toBeFalse()
        ->and($resolver->for(searchSqlConnection('pgsql'))->search())
        ->not->toBeInstanceOf(Pending::class);
});

test('DB-7: building the MySQL-family search SQL is what asks for the engine', function () {
    $connection = searchSqlConnection('mysql', MySqlConnection::class);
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

test('MariaDB: a row carrying hidden fields whose data holds a backslash matches nothing (probe run 175)', function () {
    $maria = new MySqlFamilySearchSql(fn () => Engine::MariaDb);
    $mysql = new MySqlFamilySearchSql(fn () => Engine::MySql);
    $guard = "LOCATE(X'5C', CAST(d AS BINARY)) = 0 AND LOCATE(X'5C', CAST(a AS BINARY)) = 0 AND NOT ";

    $hidden = $maria->visibleTermMatch('d', 'a', 'x', HiddenFieldSubject::appUser(5));
    $open = $maria->visibleTermMatch('d', 'a', 'x', null)->sql;

    // Once, at the head of the redacted branch, only on MariaDB, form B, no new binding;
    // the open branch (no hidden fields on the row) is the unguarded match.
    expect($hidden->sql)->toContain(' THEN ('.$guard)
        ->and(substr_count($hidden->sql, 'LOCATE('))->toBe(2)
        ->and($hidden->sql)->toEndWith(" ELSE {$open} END)")
        ->and($hidden->bindings)->toHaveCount(4)
        ->and($maria->visibleTermMatch('d', 'a', 'x', null)->sql)->not->toContain('LOCATE(')
        ->and($mysql->visibleTermMatch('d', 'a', 'x', HiddenFieldSubject::appUser(5))->sql)->not->toContain('LOCATE(');
});

test('MariaDB: string values are enumerated and compared under the collation, not by JSON_SEARCH (probe run 175)', function () {
    $maria = new MySqlFamilySearchSql(fn () => Engine::MariaDb);
    $mysql = new MySqlFamilySearchSql(fn () => Engine::MySql);

    $mariaOpen = $maria->visibleTermMatch('d', 'a', 'x', null);
    $mysqlOpen = $mysql->visibleTermMatch('d', 'a', 'x', null);

    expect($mariaOpen->sql)->not->toContain('JSON_SEARCH(')
        ->and($mariaOpen->sql)->toContain("'\$', '\$**.*', '\$**[*]'), JSON_ARRAY())")
        ->and($mariaOpen->sql)->toContain(' AS search_values WHERE CAST(JSON_TYPE(')
        ->and($mariaOpen->sql)->toContain(" AS BINARY) = 'STRING' AND JSON_UNQUOTE(")
        ->and($mariaOpen->sql)->toContain(") LIKE ? COLLATE utf8mb4_uca1400_as_ci ESCAPE '!')")
        ->and($mariaOpen->bindings)->toHaveCount(2)
        ->and($maria->visibleTermMatch('d', 'a', 'x', HiddenFieldSubject::appUser(5))->bindings)->toHaveCount(4)
        ->and($mysqlOpen->sql)->toContain('JSON_SEARCH(')
        ->and($mysqlOpen->sql)->not->toContain('search_values');
});

test('MySQL: the open match without a subject is a scalar count, not a top-level EXISTS (F1 run 4ca0c93f)', function () {
    $mysql = new MySqlFamilySearchSql(fn () => Engine::MySql);
    $maria = new MySqlFamilySearchSql(fn () => Engine::MariaDb);

    $open = $mysql->visibleTermMatch('d', 'a', 'x', null);
    $hidden = $mysql->visibleTermMatch('d', 'a', 'x', HiddenFieldSubject::appUser(5));

    expect($open->sql)->toStartWith('((SELECT COUNT(*) FROM JSON_TABLE(COALESCE(JSON_KEYS(d), JSON_ARRAY())')
        ->and($open->sql)->toEndWith(' > 0)')
        ->and($open->sql)->not->toStartWith('(EXISTS')
        ->and(substr_count($open->sql, '('))->toBe(substr_count($open->sql, ')'))
        ->and($open->bindings)->toHaveCount(2)
        // Inside CASE (a subject with hidden fields) and on MariaDB the EXISTS form stays.
        ->and($hidden->sql)->not->toContain('SELECT COUNT(*)')
        ->and($maria->visibleTermMatch('d', 'a', 'x', null)->sql)->toStartWith('(EXISTS (SELECT 1 FROM JSON_TABLE(');
});
