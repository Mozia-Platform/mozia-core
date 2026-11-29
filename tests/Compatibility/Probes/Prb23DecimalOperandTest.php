<?php

use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeTargets;
use Tests\TestCase;

/**
 * PRB-23 -- a DECIMAL compared with a bound operand (contract 4.1 `numericOperand`, Q9; DB-4).
 *
 * PDO binds every operand as a string. MySQL compares DECIMAL with a string as DOUBLE, so
 * values that differ beyond double precision compare equal. DB-4 therefore renders the
 * numeric operand as `CAST(? AS DECIMAL(65,30))`. This pins that the cast form is exact,
 * over a plain DECIMAL column and over the dialect's `numericValue` of a JSON integer,
 * and records whether the string form is inexact (the reason for the cast).
 */
uses(TestCase::class)->group('probes');

afterEach(fn () => ProbeTargets::cleanup());
afterAll(fn () => ProbeReport::write());

it('PRB-23 CAST(? AS DECIMAL(65,30)) compares exactly where a string operand does not', function (string $engine): void {
    $db = ProbeTargets::connect($engine);
    ProbeTargets::table($db, $engine, 'probe_prb23', 'id INT PRIMARY KEY, d DECIMAL(65,30) NOT NULL, data JSON NOT NULL');

    $db->insert('INSERT INTO probe_prb23 (id, d, data) VALUES (1, ?, ?), (2, ?, ?), (3, ?, ?)', [
        '0.1', '{"n": 12345678901234567890}',
        '0.100000000000000001', '{"n": 12345678901234567891}',
        '0.2', '{"n": 5}',
    ]);

    $numeric = "CASE WHEN JSON_TYPE(JSON_EXTRACT(data, '$.\"n\"')) IN ('INTEGER', 'UNSIGNED INTEGER', 'DOUBLE', 'DECIMAL') "
        ."THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(data, '$.\"n\"')) AS DECIMAL(65,30)) END";

    $ids = fn (string $where, string $operand) => array_map('intval', array_column(
        $db->select("SELECT id FROM probe_prb23 WHERE {$where} ORDER BY id", [$operand]), 'id'
    ));

    $observed = [
        'column_string_operand' => $ids('d = ?', '0.1'),
        'column_cast_operand' => $ids('d = CAST(? AS DECIMAL(65,30))', '0.1'),
        'column_cast_operand_range' => $ids('d > CAST(? AS DECIMAL(65,30))', '0.1'),
        'json_string_operand' => $ids("{$numeric} = ?", '12345678901234567890'),
        'json_cast_operand' => $ids("{$numeric} = CAST(? AS DECIMAL(65,30))", '12345678901234567890'),
        'json_cast_operand_range' => $ids("{$numeric} > CAST(? AS DECIMAL(65,30))", '12345678901234567890'),
    ];

    ProbeReport::observe('PRB-23', $engine, 'comparisons', $observed);

    expect($observed['column_cast_operand'])->toBe([1])
        ->and($observed['column_cast_operand_range'])->toBe([2, 3])
        ->and($observed['json_cast_operand'])->toBe([1])
        ->and($observed['json_cast_operand_range'])->toBe([2]);
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-23');

/*
 * PDO sends a PHP float as its string form, and PHP prints small and large floats with an
 * exponent: (string) 1.0E-7 is "1.0E-7". DB-4's `numericOperand()` is that string cast to
 * DECIMAL(65,30), so the cast must read the exponent form exactly, and the comparison with
 * `numericValue` (DB-4's exact expression) must hold for values stored the same way.
 */
it('PRB-23 CAST(? AS DECIMAL(65,30)) reads the exponent forms PHP floats bind as', function (string $engine): void {
    $db = ProbeTargets::connect($engine);
    ProbeTargets::table($db, $engine, 'probe_prb23e', 'id INT PRIMARY KEY, data JSON NOT NULL');

    $casts = [
        '1.0E-7' => '0.000000100000000000000000000000',
        '1e-7' => '0.000000100000000000000000000000',
        '1.0E+21' => '1000000000000000000000.000000000000000000000000000000',
        '1E2' => '100.000000000000000000000000000000',
        '-1.5E-3' => '-0.001500000000000000000000000000',
        '1.0E-30' => '0.000000000000000000000000000001',
        '0.1' => '0.100000000000000000000000000000',
    ];

    $castText = [];
    foreach (array_keys($casts) as $literal) {
        $castText[$literal] = ProbeReport::attempt(fn () => $db->scalar('SELECT CAST(CAST(? AS DECIMAL(65,30)) AS CHAR)', [(string) $literal]));
    }

    $floats = [1 => 1.0E-7, 2 => 1.0E+21, 3 => 0.1, 4 => 1.5E-3, 5 => 100.0];
    foreach ($floats as $id => $value) {
        $db->insert('INSERT INTO probe_prb23e (id, data) VALUES (?, ?)', [$id, json_encode(['n' => $value])]);
    }

    $json = "json_extract(data, '$.\"n\"')";
    $numeric = "(CASE WHEN JSON_TYPE({$json}) IN ('INTEGER', 'UNSIGNED INTEGER', 'DOUBLE', 'DECIMAL') THEN CAST(JSON_UNQUOTE({$json}) AS DECIMAL(65,30)) END)";

    $matches = [];
    foreach ($floats as $id => $value) {
        $matches[(string) $value] = ProbeReport::attempt(fn () => array_map('intval', array_column(
            $db->select("SELECT id FROM probe_prb23e WHERE {$numeric} = CAST(? AS DECIMAL(65,30)) ORDER BY id", [(string) $value]), 'id'
        )));
    }

    $stored = [];
    foreach ($db->select("SELECT id, JSON_UNQUOTE({$json}) AS n FROM probe_prb23e ORDER BY id") as $row) {
        $stored[(int) $row->id] = $row->n;
    }

    ProbeReport::observe('PRB-23', $engine, 'exponent_casts', $castText);
    ProbeReport::observe('PRB-23', $engine, 'exponent_operand_matches', $matches);
    ProbeReport::observe('PRB-23', $engine, 'exponent_stored_text', $stored);

    expect($castText)->toBe(array_map(fn ($text) => ['ok' => $text], $casts))
        ->and($matches)->toBe(array_combine(
            array_map(fn ($v) => (string) $v, $floats),
            array_map(fn ($id) => ['ok' => [$id]], array_keys($floats))
        ));
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-23');
