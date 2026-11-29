<?php

use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeTargets;
use Tests\TestCase;

/**
 * PRB-22 -- `max_sort_length` against the cursor comparator for long string sort keys (contract 4.1, D4; DB-4 Q7).
 *
 * A D4 cursor page orders by the string key and continues with `key > :last` (with the id
 * as tie-breaker). The ORDER BY may compare only the first `max_sort_length` bytes while
 * the comparison operator compares the whole string. If they disagree, rows that differ
 * only after that prefix are ordered by id in the sort but by content in the comparator,
 * and a cursor walk can skip or repeat rows. This pins whether the two agree for keys that
 * share a 1,500-character prefix, under the D4 key expression.
 */
uses(TestCase::class)->group('probes');

afterEach(fn () => ProbeTargets::cleanup());
afterAll(fn () => ProbeReport::write());

it('PRB-22 ORDER BY and the comparator agree on keys longer than max_sort_length', function (string $engine): void {
    $db = ProbeTargets::connect($engine);
    $bin = ProbeTargets::binCollation($engine);
    ProbeTargets::table($db, $engine, 'probe_prb22', 'id INT PRIMARY KEY, data JSON NOT NULL');

    $prefix = str_repeat('x', 1500);
    $keys = [1 => $prefix.'c', 2 => $prefix.'a', 3 => $prefix.'b', 4 => 'y'];
    foreach ($keys as $id => $key) {
        $db->insert('INSERT INTO probe_prb22 (id, data) VALUES (?, ?)', [$id, json_encode(['s' => $key])]);
    }

    $sortKey = "(CASE JSON_TYPE(JSON_EXTRACT(data, '$.\"s\"')) WHEN 'STRING' THEN JSON_UNQUOTE(JSON_EXTRACT(data, '$.\"s\"')) END) COLLATE {$bin}";

    $order = array_map('intval', array_column($db->select("SELECT id FROM probe_prb22 ORDER BY {$sortKey}, id"), 'id'));

    $walk = [];
    $last = null;
    for ($guard = 0; $guard < 10; $guard++) {
        $row = $last === null
            ? $db->selectOne("SELECT id, {$sortKey} AS k FROM probe_prb22 ORDER BY {$sortKey}, id LIMIT 1")
            : $db->selectOne("SELECT id, {$sortKey} AS k FROM probe_prb22 WHERE ({$sortKey} > ? OR ({$sortKey} = ? AND id > ?)) ORDER BY {$sortKey}, id LIMIT 1", [$last->k, $last->k, $last->id]);

        if ($row === null) {
            break;
        }

        $walk[] = (int) $row->id;
        $last = $row;
    }

    $observed = [
        'max_sort_length' => $db->scalar('SELECT @@SESSION.max_sort_length'),
        'order_by' => $order,
        'cursor_walk' => $walk,
    ];

    ProbeReport::observe('PRB-22', $engine, 'long_keys', $observed);

    // Byte order of the keys: prefix+a (2), prefix+b (3), prefix+c (1), then 'y' (4).
    expect($order)->toBe([2, 3, 1, 4])
        ->and($walk)->toBe($order);
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-22');
