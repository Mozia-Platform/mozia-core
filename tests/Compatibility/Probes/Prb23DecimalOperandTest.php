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
