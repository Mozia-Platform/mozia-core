<?php

use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeTargets;
use Tests\TestCase;

/**
 * PRB-03 -- JSON_TABLE correlated to the outer row inside EXISTS in WHERE (DB-6, DB-7, DB-8).
 *
 * The record read ACL, search and the A2 reference check all put
 * `EXISTS (SELECT 1 FROM JSON_TABLE(<outer column>, ...) ...)` in a WHERE clause. That
 * needs MySQL >= 8.0.14 and MariaDB's JSON_TABLE to accept a lateral reference to the
 * outer row. This pins it in the three places Core uses it: a row filter, a COUNT, and an
 * ordered, limited page.
 */
uses(TestCase::class)->group('probes');

afterEach(fn () => ProbeTargets::cleanup());
afterAll(fn () => ProbeReport::write());

it('PRB-03 a correlated JSON_TABLE works inside EXISTS in WHERE', function (string $engine): void {
    $db = ProbeTargets::connect($engine);
    ProbeTargets::table($db, $engine, 'probe_prb03', 'id INT PRIMARY KEY, acl JSON');

    $rows = [
        1 => ['read' => ['app_users' => [5, 7]]],
        2 => ['read' => ['app_users' => [8]]],
        3 => ['read' => ['app_users' => [7, 5]]],
        4 => ['read' => ['app_users' => []]],
        5 => (object) [],
    ];

    foreach ($rows as $id => $acl) {
        $db->insert('INSERT INTO probe_prb03 (id, acl) VALUES (?, ?)', [$id, json_encode($acl)]);
    }

    $exists = 'EXISTS (SELECT 1 FROM JSON_TABLE(t.acl, \'$."read"."app_users"[*]\' COLUMNS (v JSON PATH \'$\')) g '
        .'WHERE JSON_TYPE(g.v) IN (\'INTEGER\', \'UNSIGNED INTEGER\') AND CAST(g.v AS CHAR) = ?)';

    $observed = [
        'filter' => ProbeReport::attempt(fn () => array_map('intval', array_column(
            $db->select("SELECT t.id FROM probe_prb03 t WHERE {$exists} ORDER BY t.id", ['5']), 'id'
        ))),
        'count' => ProbeReport::attempt(fn () => (int) $db->scalar("SELECT COUNT(*) FROM probe_prb03 t WHERE {$exists}", ['5'])),
        'page' => ProbeReport::attempt(fn () => array_map('intval', array_column(
            $db->select("SELECT t.id FROM probe_prb03 t WHERE t.id > ? AND {$exists} ORDER BY t.id DESC LIMIT 1", [0, '5']), 'id'
        ))),
        'or_creator' => ProbeReport::attempt(fn () => array_map('intval', array_column(
            $db->select("SELECT t.id FROM probe_prb03 t WHERE (t.id = 5 OR {$exists}) ORDER BY t.id", ['8']), 'id'
        ))),
    ];

    foreach ($observed as $key => $value) {
        ProbeReport::observe('PRB-03', $engine, $key, $value);
    }

    expect($observed)->toBe([
        'filter' => ['ok' => [1, 3]],
        'count' => ['ok' => 2],
        'page' => ['ok' => [3]],
        'or_creator' => ['ok' => [2, 5]],
    ]);
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-03');
