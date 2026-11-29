<?php

use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeTargets;
use Tests\TestCase;

/**
 * PRB-11 -- binary NO PAD collations and the collation of JSON results (contract 4.1, 4.3, 4.9; DB-3, DB-4, DB-6).
 *
 * Identity columns (4.9) need byte equality with significant trailing spaces; the D4
 * record sort and compare need byte order; the role grant needs byte equality on a JSON
 * string. This pins, per engine:
 *  - the binary NO PAD collation exists and behaves as one on a column;
 *  - what collation JSON_UNQUOTE results carry (MySQL: utf8mb4_bin, PAD SPACE -- the
 *    reason `stringEquals` keeps a length guard);
 *  - `COLLATE <bin>` applies to a CASE over JSON_UNQUOTE and gives byte order;
 *  - `CAST(x AS BINARY)` equality is NO PAD.
 */
uses(TestCase::class)->group('probes');

afterEach(fn () => ProbeTargets::cleanup());
afterAll(fn () => ProbeReport::write());

it('PRB-11 the binary NO PAD collation behaves as the dialect assumes', function (string $engine): void {
    $db = ProbeTargets::connect($engine);
    $bin = ProbeTargets::binCollation($engine);

    ProbeTargets::table($db, $engine, 'probe_prb11', "id INT PRIMARY KEY, s VARCHAR(64) COLLATE {$bin} NOT NULL, doc JSON NOT NULL");

    $strings = [1 => 'a', 2 => 'B', 3 => 'b', 4 => 'A', 5 => 'a ', 6 => 'é', 7 => 'Z', 8 => '_'];
    foreach ($strings as $id => $s) {
        $db->insert('INSERT INTO probe_prb11 (id, s, doc) VALUES (?, ?, ?)', [$id, $s, json_encode(['k' => $s])]);
    }

    $one = fn (string $sql, array $bindings = []) => ProbeReport::attempt(fn () => $db->scalar($sql, $bindings));
    $key = "(CASE JSON_TYPE(JSON_EXTRACT(doc, '$.\"k\"')) WHEN 'STRING' THEN JSON_UNQUOTE(JSON_EXTRACT(doc, '$.\"k\"')) END) COLLATE {$bin}";
    $e = "JSON_UNQUOTE(JSON_EXTRACT(doc, '$.\"k\"'))";

    $observed = [
        'collation_exists' => $one('SELECT COUNT(*) FROM information_schema.COLLATIONS WHERE COLLATION_NAME = ?', [$bin]),
        'show_collation' => ProbeReport::attempt(fn () => array_map(fn ($r) => (array) $r, $db->select("SHOW COLLATION LIKE '{$bin}'"))),
        'column_trailing_space_equal' => $one("SELECT COUNT(*) FROM probe_prb11 WHERE s = 'a '"),
        'column_a_equal' => $one("SELECT COUNT(*) FROM probe_prb11 WHERE s = 'a'"),
        'column_case_equal' => $one("SELECT COUNT(*) FROM probe_prb11 WHERE s = 'A'"),
        'column_shorter_sorts_first' => $one("SELECT CASE WHEN CAST('a' AS CHAR) COLLATE {$bin} < CAST('a ' AS CHAR) COLLATE {$bin} THEN 1 ELSE 0 END"),
        'json_unquote_collation' => $one("SELECT COLLATION({$e}) FROM probe_prb11 WHERE id = 1"),
        'json_column_collation' => $one('SELECT COLLATION(doc) FROM probe_prb11 WHERE id = 1'),
        'json_unquote_pad_space_equal' => $one("SELECT COUNT(*) FROM probe_prb11 WHERE id = 1 AND {$e} = 'a '"),
        'json_unquote_guarded_equal' => $one("SELECT COUNT(*) FROM probe_prb11 WHERE id = 1 AND ({$e} IS NOT NULL AND {$e} = ? AND CHAR_LENGTH({$e}) = CHAR_LENGTH(?))", ['a ', 'a ']),
        'json_unquote_guarded_self' => $one("SELECT COUNT(*) FROM probe_prb11 WHERE id = 5 AND ({$e} IS NOT NULL AND {$e} = ? AND CHAR_LENGTH({$e}) = CHAR_LENGTH(?))", ['a ', 'a ']),
        'case_key_collation' => $one("SELECT COLLATION({$key}) FROM probe_prb11 WHERE id = 1"),
        'case_key_order' => ProbeReport::attempt(fn () => array_column($db->select("SELECT s FROM probe_prb11 ORDER BY {$key}, id"), 's')),
        'case_key_range' => ProbeReport::attempt(fn () => array_column($db->select("SELECT s FROM probe_prb11 WHERE {$key} > CAST(? AS CHAR) COLLATE {$bin} ORDER BY {$key}, id", ['a']), 's')),
        'binary_trailing_space_equal' => $one("SELECT CAST('a' AS BINARY) = CAST('a ' AS BINARY)"),
        'binary_case_equal' => $one("SELECT CAST('A' AS BINARY) = CAST('a' AS BINARY)"),
        'binary_role_grant' => $one("SELECT COUNT(*) FROM probe_prb11 WHERE CAST({$e} AS BINARY) = CAST(? AS BINARY)", ['a']),
    ];

    foreach ($observed as $name => $value) {
        ProbeReport::observe('PRB-11', $engine, $name, $value);
    }

    $byteOrder = array_values($strings);
    sort($byteOrder, SORT_STRING);

    expect((int) ($observed['collation_exists']['ok'] ?? 0))->toBe(1)
        ->and((int) $observed['column_trailing_space_equal']['ok'])->toBe(0)
        ->and((int) $observed['column_a_equal']['ok'])->toBe(1)
        ->and((int) $observed['column_case_equal']['ok'])->toBe(0)
        ->and((int) $observed['column_shorter_sorts_first']['ok'])->toBe(1)
        ->and((int) $observed['json_unquote_guarded_equal']['ok'])->toBe(0)
        ->and((int) $observed['json_unquote_guarded_self']['ok'])->toBe(1)
        ->and($observed['case_key_collation'])->toBe(['ok' => $bin])
        ->and($observed['case_key_order'])->toBe(['ok' => $byteOrder])
        ->and($observed['case_key_range'])->toBe(['ok' => array_values(array_filter($byteOrder, fn ($s) => strcmp($s, 'a') > 0))])
        ->and((int) $observed['binary_trailing_space_equal']['ok'])->toBe(0)
        ->and((int) $observed['binary_case_equal']['ok'])->toBe(0)
        ->and((int) $observed['binary_role_grant']['ok'])->toBe(1);

    if (ProbeTargets::isMySql($engine)) {
        expect($observed['json_unquote_collation'])->toBe(['ok' => 'utf8mb4_bin']);
    }
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-11');
