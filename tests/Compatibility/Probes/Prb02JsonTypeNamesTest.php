<?php

use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeTargets;
use Tests\TestCase;

/**
 * PRB-02 -- JSON_TYPE names, and JSON null versus a missing key (contract 3, 4.1; DB-4, DB-6).
 *
 * `numericValue` accepts `JSON_TYPE IN ('INTEGER','UNSIGNED INTEGER','DOUBLE','DECIMAL')`
 * and `isJsonNull` tests `'NULL'`; the ACL id grant accepts only the two integer names. A
 * different name on either engine would silently drop rows from a filter or a grant.
 * The document is written as Core writes it (json_encode text), so MariaDB keeps the
 * literal spelling and MySQL parses it.
 */
uses(TestCase::class)->group('probes');

afterEach(fn () => ProbeTargets::cleanup());
afterAll(fn () => ProbeReport::write());

it('PRB-02 JSON_TYPE names each JSON value as the dialect expects', function (string $engine): void {
    $db = ProbeTargets::connect($engine);
    ProbeTargets::table($db, $engine, 'probe_prb02', 'id INT PRIMARY KEY, doc JSON');

    // Hand-written so each number keeps the spelling under test (json_encode would print 5.0 as 5.0
    // but 1e2 as 100.0).
    $db->insert('INSERT INTO probe_prb02 (id, doc) VALUES (1, ?)', [
        '{"int": 5, "neg": -5, "i64": 9223372036854775807, "u64": 18446744073709551615, '
        .'"beyond": 123456789012345678901234567890, "dbl": 5.5, "five0": 5.0, "exp": 1e2, '
        .'"dec": 0.1, "str": "s", "numstr": "5", "t": true, "f": false, "n": null, '
        .'"arr": [1], "obj": {"a": 1}, "e25": 1.0e+25, "e300": 1.5e+300}',
    ]);

    // e25/e300: the integral floats json_encode writes with a fraction digit (1.0e+25), never as
    // 1e25 (contract section 8, C3).
    $keys = ['int', 'neg', 'i64', 'u64', 'beyond', 'dbl', 'five0', 'exp', 'dec', 'e25', 'e300', 'str', 'numstr', 't', 'f', 'n', 'arr', 'obj', 'missing'];
    $types = [];

    foreach ($keys as $key) {
        $types[$key] = $db->scalar("SELECT JSON_TYPE(JSON_EXTRACT(doc, '$.\"{$key}\"')) FROM probe_prb02 WHERE id = 1");
    }

    $nullness = (array) $db->selectOne(
        'SELECT JSON_EXTRACT(doc, \'$."missing"\') IS NULL AS missing_is_sql_null, '
        .'JSON_EXTRACT(doc, \'$."n"\') IS NULL AS json_null_is_sql_null, '
        .'JSON_UNQUOTE(JSON_EXTRACT(doc, \'$."n"\')) AS json_null_unquoted '
        .'FROM probe_prb02 WHERE id = 1'
    );

    $decimal = ProbeReport::attempt(fn () => $db->scalar('SELECT JSON_TYPE(CAST(CAST(1.5 AS DECIMAL(5,2)) AS JSON))'));

    ProbeReport::observe('PRB-02', $engine, 'json_type', $types);
    ProbeReport::observe('PRB-02', $engine, 'null_vs_missing', $nullness);
    ProbeReport::observe('PRB-02', $engine, 'cast_decimal_as_json', $decimal);

    // Re-pinned after probe run 173 (contract section 8, C3): each engine's own names. MySQL
    // names int64 max UNSIGNED INTEGER and parses 1e2 as a DOUBLE; MariaDB classifies the
    // literal, so int64 max and 1e2 are INTEGER there. Both integer names are accepted
    // everywhere Core tests for an integer. Core never writes 1e2: json_encode writes an
    // integral float with a fraction digit, which MariaDB must name DOUBLE (e25, e300; if it
    // does not, DB-7 must exclude them from nameableInteger()).
    $mysql = ProbeTargets::isMySql($engine);
    $expected = [
        'int' => 'INTEGER',
        'neg' => 'INTEGER',
        'i64' => $mysql ? 'UNSIGNED INTEGER' : 'INTEGER',
        'u64' => $mysql ? 'UNSIGNED INTEGER' : 'INTEGER',
        'dbl' => 'DOUBLE',
        'five0' => 'DOUBLE',
        'exp' => $mysql ? 'DOUBLE' : 'INTEGER',
        'dec' => 'DOUBLE',
        'e25' => 'DOUBLE',
        'e300' => 'DOUBLE',
        'str' => 'STRING',
        'numstr' => 'STRING',
        't' => 'BOOLEAN',
        'f' => 'BOOLEAN',
        'n' => 'NULL',
        'arr' => 'ARRAY',
        'obj' => 'OBJECT',
        'missing' => null,
    ];

    // `beyond` (wider than 64 bits) is recorded only: MySQL parses it as a DOUBLE, MariaDB
    // classifies the literal; neither is an id Core can grant on.
    expect(array_diff_key($types, ['beyond' => true]))->toBe($expected)
        ->and((int) $nullness['missing_is_sql_null'])->toBe(1)
        ->and((int) $nullness['json_null_is_sql_null'])->toBe(0);

    if (ProbeTargets::isMySql($engine)) {
        expect($decimal)->toBe(['ok' => 'DECIMAL']);
    }
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-02');
