<?php

use App\Support\Database\Dialect\Contracts\Pending;
use App\Support\Database\Dialect\DialectResolver;
use App\Support\Database\Dialect\MySql\MySqlFamilyLockingSql;
use App\Support\Database\Dialect\MySql\MySqlFamilyRelationReferenceSql;
use App\Support\Database\Dialect\Postgres\PostgresLockingSql;
use App\Support\Database\Dialect\Postgres\PostgresRelationReferenceSql;
use App\Support\Schema\LegacyRelationDeleteRules;
use Illuminate\Database\Connection;
use Tests\TestCase;

uses(TestCase::class);

/*
| DB-8: the A2 relation reference SQL (RelationReferenceSql) and, for the concern classes,
| whether they are real SQL. PostgreSQL's reference SQL moved out of
| LegacyRelationDeleteRules without changing a byte: the strings below are what that class
| built before the move. The MySQL family's SQL is new; its bindings are pinned in order,
| since a slip there would test the wrong value without failing to parse.
*/

/** A connection of $driver that is never opened. */
function db8Connection(string $driver): Connection
{
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getDriverName')->andReturn($driver);

    return $connection;
}

const DB8_DATA = '"records"."data"';

/*
| PostgreSQL's SQL as DB-8 moved it, then PGC-11 (an object keyed exactly "0".."n-1" is
| its list of values), PGC-12 (the explicit whitespace class, a binding) and DB-8b (that
| whitespace stripped before the numeric cast) on purpose.
*/
const DB8_PG_IDS = 'FROM (SELECT "records"."data" -> CAST(? AS text) AS j) AS src '
    ."CROSS JOIN LATERAL jsonb_array_elements(CASE jsonb_typeof(src.j) WHEN 'array' THEN src.j "
    ."WHEN 'object' THEN CASE WHEN NOT EXISTS (SELECT 1 FROM jsonb_object_keys(src.j) AS k(name) WHERE NOT CASE "
    ."WHEN k.name ~ '^(0|[1-9][0-9]{0,8})\$' THEN CAST(k.name AS integer) < (SELECT count(*) FROM jsonb_object_keys(src.j)) ELSE false END) "
    .'THEN (SELECT jsonb_agg(o.value) FROM jsonb_each(src.j) AS o) ELSE jsonb_build_array(src.j) END '
    .'ELSE jsonb_build_array(src.j) END) AS rel(e) '
    ."CROSS JOIN LATERAL (SELECT CASE jsonb_typeof(rel.e) WHEN 'number' THEN trunc(CAST(rel.e #>> '{}' AS numeric)) "
    ."WHEN 'string' THEN CASE WHEN (rel.e #>> '{}') ~ CAST(? AS text) "
    ."THEN trunc(CAST(regexp_replace(rel.e #>> '{}', CAST(? AS text), '', 'g') AS numeric)) END END AS n) AS ids";

test('the PostgreSQL reference and lock concerns are real SQL, not Pending', function () {
    $dialect = (new DialectResolver)->for(db8Connection('pgsql'));

    expect($dialect->relations())->toBeInstanceOf(PostgresRelationReferenceSql::class)
        ->not->toBeInstanceOf(Pending::class)
        ->and($dialect->locks())->toBeInstanceOf(PostgresLockingSql::class)
        ->not->toBeInstanceOf(Pending::class);
});

test('PostgreSQL reference SQL is the moved SQL with PGC-11 and PGC-12', function () {
    $pattern = LegacyRelationDeleteRules::NUMERIC_STRING_PATTERN;
    $trim = LegacyRelationDeleteRules::NUMERIC_STRING_TRIM_PATTERN;
    $relations = new PostgresRelationReferenceSql;

    $byId = $relations->referencesId(DB8_DATA, 'customer', 42);
    $live = $relations->referencesLiveRecordIn(DB8_DATA, 'customer', 7, 9);

    expect($byId->sql)->toBe('EXISTS (SELECT 1 '.DB8_PG_IDS.' WHERE ids.n = CAST(? AS numeric))')
        ->and($byId->bindings)->toBe(['customer', $pattern, $trim, 42])
        ->and($live->sql)->toBe('EXISTS (SELECT 1 '.DB8_PG_IDS.' WHERE EXISTS ('
            .'SELECT 1 FROM records AS t WHERE t.app_id = ? AND t.collection_id = ? AND t.deleted_at IS NULL '
            .'AND t.id = CASE WHEN ids.n >= 1 AND ids.n <= 9223372036854775807 THEN CAST(ids.n AS bigint) END))')
        ->and($live->bindings)->toBe(['customer', $pattern, $trim, 7, 9]);
});

test('the MySQL-family reference and lock concerns are real SQL, not Pending', function (string $driver) {
    $dialect = (new DialectResolver)->for(db8Connection($driver));

    expect($dialect->relations())->toBeInstanceOf(MySqlFamilyRelationReferenceSql::class)
        ->not->toBeInstanceOf(Pending::class)
        ->and($dialect->locks())->toBeInstanceOf(MySqlFamilyLockingSql::class)
        ->not->toBeInstanceOf(Pending::class);
})->with(['mysql', 'mariadb']);

test('every engine reads the numeric-string pattern with PHP\'s whitespace, not Unicode\'s (PGC-12)', function () {
    expect(LegacyRelationDeleteRules::NUMERIC_STRING_PATTERN)
        ->toBe('^[ \t\n\r\x0B\f]*\+?([0-9]+(\.[0-9]*)?|\.[0-9]+)([eE][+-]?0*[0-9]{1,4})?[ \t\n\r\x0B\f]*$')
        ->not->toContain('\s');

    // The MySQL family ends at end of input (\z): ICU's $ would also stop before a final
    // U+0085, U+2028 or U+2029 (QA2-DB8-1). PostgreSQL's $ is already end of string.
    expect(MySqlFamilyRelationReferenceSql::numericStringPattern())
        ->toBe('^[ \t\n\r\x0B\f]*\+?([0-9]+(\.[0-9]*)?|\.[0-9]+)([eE][+-]?0*[0-9]{1,4})?[ \t\n\r\x0B\f]*\z')
        ->and(MySqlFamilyRelationReferenceSql::numericStringTrimPattern())
        ->toBe('^[ \t\n\r\x0B\f]+|[ \t\n\r\x0B\f]+\z')
        ->and(preg_match('/'.MySqlFamilyRelationReferenceSql::numericStringPattern().'/u', "5\u{2028}"))->toBe(0)
        ->and(preg_match('/'.MySqlFamilyRelationReferenceSql::numericStringPattern().'/u', "\t5 \n"))->toBe(1);
});

test('every engine strips the same whitespace before the numeric cast (DB-8b)', function () {
    expect(LegacyRelationDeleteRules::NUMERIC_STRING_TRIM_PATTERN)
        ->toBe('^[ \t\n\r\x0B\f]+|[ \t\n\r\x0B\f]+$');

    // The strip pattern removes exactly what the match pattern allows around a number.
    foreach (["\t\n5", "5 \r\n", " \x0B\f5\t"] as $value) {
        expect(preg_replace('/'.LegacyRelationDeleteRules::NUMERIC_STRING_TRIM_PATTERN.'/', '', $value))->toBe('5')
            ->and(preg_match('/'.LegacyRelationDeleteRules::NUMERIC_STRING_PATTERN.'/', $value))->toBe(1);
    }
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

test('MySQL-family reference SQL reads scalars, lists and index-keyed objects, with every binding in place', function () {
    $relations = new MySqlFamilyRelationReferenceSql;
    $path = '$."customer"';
    $pattern = MySqlFamilyRelationReferenceSql::numericStringPattern();
    $trim = MySqlFamilyRelationReferenceSql::numericStringTrimPattern();
    $stripped = [$path, $trim];
    $number = [$path, $path, $path, $path, $path, $path, $path, $pattern, ...$stripped, ...$stripped, ...$stripped, ...$stripped];
    $indexKeyed = [$path, $path, $path, $path, $path];

    $byId = $relations->referencesId('`records`.`data`', 'customer', 42);
    $live = $relations->referencesLiveRecordIn('`records`.`data`', 'customer', 7, 9);

    expect($byId->bindings)->toBe([...$number, 42, $path, $path, ...$number, 42, ...$indexKeyed, $path, $path, ...$number, 42])
        ->and(substr_count($byId->sql, '?'))->toBe(count($byId->bindings))
        ->and($byId->sql)->toContain("JSON_TABLE(CASE WHEN CAST(JSON_TYPE(JSON_EXTRACT(`records`.`data`, ?)) AS BINARY) = 'ARRAY' THEN JSON_EXTRACT(`records`.`data`, ?) ELSE JSON_ARRAY() END")
        ->toContain("'\$[*]' COLUMNS (i FOR ORDINALITY)) AS g")
        ->toContain('TRUNCATE(CAST(CONVERT(JSON_UNQUOTE(')
        ->toContain("TRUNCATE(CAST(REGEXP_REPLACE(CONVERT(JSON_UNQUOTE(JSON_EXTRACT(`records`.`data`, ?)) USING utf8mb4) COLLATE utf8mb4_bin, ?, '') AS DECIMAL(65,30)), 0)")
        ->toContain("CAST(TRUNCATE(CAST(REGEXP_REPLACE(CONVERT(JSON_UNQUOTE(JSON_EXTRACT(`records`.`data`, ?)) USING utf8mb4) COLLATE utf8mb4_bin, ?, '') AS DOUBLE), 0) AS DECIMAL(65,30))")
        ->not->toContain('TRIM(')
        ->toContain('CONVERT(JSON_UNQUOTE(JSON_EXTRACT(`records`.`data`, ?)) USING utf8mb4) COLLATE utf8mb4_bin REGEXP ?')
        ->toContain("CAST(JSON_TYPE(JSON_EXTRACT(`records`.`data`, ?)) AS BINARY) IN ('INTEGER', 'UNSIGNED INTEGER', 'DOUBLE', 'DECIMAL')")
        ->toContain('JSON_LENGTH(JSON_EXTRACT(`records`.`data`, ?)) = (SELECT COUNT(*) FROM JSON_TABLE(')
        ->toContain("WHERE JSON_CONTAINS_PATH(JSON_EXTRACT(`records`.`data`, ?), 'one', CONCAT('\$.\"', kk.ki - 1, '\"'))")
        ->toContain("JSON_TABLE(CASE WHEN CAST(JSON_TYPE(JSON_EXTRACT(`records`.`data`, ?)) AS BINARY) = 'OBJECT' THEN JSON_KEYS(JSON_EXTRACT(`records`.`data`, ?)) ELSE JSON_ARRAY() END, '\$[*]' COLUMNS (i FOR ORDINALITY)) AS h")
        ->not->toContain('JSON_TABLE(JSON_KEYS(')
        ->and($live->bindings)->toBe([...$number, 7, 9, $path, $path, ...$number, 7, 9, ...$indexKeyed, $path, $path, ...$number, 7, 9])
        ->and(substr_count($live->sql, '?'))->toBe(count($live->bindings))
        ->and($live->sql)->toContain('IN (SELECT t.id FROM records AS t WHERE t.app_id = ? AND t.collection_id = ? AND t.deleted_at IS NULL)');
});

test('MySQL-family reference SQL never lets JSON-function text meet a literal or parameter bare (contract 4.12, C1)', function () {
    $relations = new MySqlFamilyRelationReferenceSql;

    foreach ([
        $relations->referencesId('`records`.`data`', 'customer', 42)->sql,
        $relations->referencesLiveRecordIn('`records`.`data`', 'customer', 7, 9)->sql,
    ] as $sql) {
        // Form B: every JSON_TYPE is compared as binary, directly around the call.
        expect(substr_count($sql, 'JSON_TYPE('))->toBe(substr_count($sql, 'CAST(JSON_TYPE('))
            // Form T: each REGEXP and REGEXP_REPLACE subject is converted text, never binary;
            // every other JSON_UNQUOTE is a numeric cast operand (rule 6).
            ->and(substr_count($sql, ' REGEXP '))->toBe(substr_count($sql, 'COLLATE utf8mb4_bin REGEXP '))
            ->and(substr_count($sql, 'REGEXP_REPLACE('))->toBe(substr_count($sql, 'REGEXP_REPLACE(CONVERT(JSON_UNQUOTE('))
            ->and(substr_count($sql, 'JSON_UNQUOTE('))->toBe(
                substr_count($sql, 'CAST(JSON_UNQUOTE(') + substr_count($sql, 'CONVERT(JSON_UNQUOTE('),
            )
            ->and($sql)->not->toContain('AS BINARY) REGEXP')
            // Form J: no string literal JSON document.
            ->not->toContain("'[]'")
            ->not->toContain("'{}'");
    }
});

test('MySQL-family exponent text goes through DOUBLE, plain text through DECIMAL (probe run 175, PRB-17)', function () {
    // MySQL's DECIMAL cast stops at the `e`: "1e4", "1E+2" and "1e00004" read as 1, so id
    // 1 was named and 10000 or 100 was not. PHP's (int) reads them through a float.
    $sql = (new MySqlFamilyRelationReferenceSql)->referencesId('`records`.`data`', 'customer', 42)->sql;
    $text = 'CONVERT(JSON_UNQUOTE(JSON_EXTRACT(`records`.`data`, ?)) USING utf8mb4) COLLATE utf8mb4_bin';
    $stripped = "REGEXP_REPLACE({$text}, ?, '')";

    foreach ([$text, $stripped] as $t) {
        expect($sql)->toContain(
            "CASE WHEN CAST({$t} AS BINARY) LIKE '%e%' OR CAST({$t} AS BINARY) LIKE '%E%' "
            ."THEN CAST(TRUNCATE(CAST({$t} AS DOUBLE), 0) AS DECIMAL(65,30)) "
            ."ELSE TRUNCATE(CAST({$t} AS DECIMAL(65,30)), 0) END"
        );
    }

    // Every DECIMAL cast of text is in the no-exponent arm; none reads exponent text.
    expect(substr_count($sql, 'AS DOUBLE)'))->toBe(substr_count($sql, " LIKE '%E%' THEN"))
        ->and(substr_count($sql, 'AS DECIMAL(65,30)), 0) END'))->toBe(substr_count($sql, " LIKE '%E%' THEN"));
});
