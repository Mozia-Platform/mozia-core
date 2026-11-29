<?php

use Illuminate\Database\Connection;
use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeTargets;
use Tests\TestCase;

/**
 * PRB-07 -- the collection-delete lock count (contract 4.5 `lockForUpdateCount`, P9; DB-8).
 *
 * pg counts the rows it locks with `fromSub(<SELECT id ... FOR UPDATE>)->count()`. The
 * contract keeps that derived-table form on MySQL and on MariaDB if it parses there, and
 * otherwise uses `SELECT COUNT(*) ... FOR UPDATE`. Either form is only correct if every
 * counted row ends up locked. A second session proves the lock: its LOCK IN SHARE MODE
 * read of each counted row must time out (1205) while the first session holds the count.
 */
uses(TestCase::class)->group('probes');

afterEach(fn () => ProbeTargets::cleanup());
afterAll(fn () => ProbeReport::write());

/**
 * Whether $sql, run in its own transaction on $b, waits for a lock (1205 after one second).
 *
 * @return bool|array<string, mixed> true if blocked, false if it ran, or the unexpected error
 */
function prb07Blocked(Connection $b, string $sql, array $bindings = []): bool|array
{
    $b->statement('SET SESSION innodb_lock_wait_timeout = 1');
    $b->beginTransaction();

    try {
        $b->select($sql, $bindings);

        return false;
    } catch (Throwable $e) {
        $error = ProbeReport::error($e);

        return $error['error'] === 1205 ? true : $error;
    } finally {
        $b->rollBack();
    }
}

it('PRB-07 a locking count locks every counted row', function (string $engine): void {
    $a = ProbeTargets::connect($engine);
    $b = ProbeTargets::connect($engine, 'b');
    ProbeTargets::table($a, $engine, 'probe_prb07', 'id INT PRIMARY KEY, grp INT NOT NULL, KEY probe_prb07_grp (grp, id)');
    $a->insert('INSERT INTO probe_prb07 (id, grp) VALUES (1, 1), (2, 1), (3, 1), (4, 2)');

    $forms = [
        'derived_table' => 'SELECT COUNT(*) AS n FROM (SELECT id FROM probe_prb07 WHERE grp = 1 ORDER BY id FOR UPDATE) t',
        'count_for_update' => 'SELECT COUNT(*) AS n FROM probe_prb07 WHERE grp = 1 FOR UPDATE',
    ];

    $observed = [];

    foreach ($forms as $form => $sql) {
        $a->beginTransaction();

        try {
            $count = ProbeReport::attempt(fn () => (int) $a->scalar($sql));
            $locks = [];

            if (isset($count['ok'])) {
                foreach ([1, 2, 3, 4] as $id) {
                    $locks[$id] = prb07Blocked($b, 'SELECT id FROM probe_prb07 WHERE id = ? LOCK IN SHARE MODE', [$id]);
                }
            }

            $observed[$form] = ['count' => $count, 'blocks_share_read_of_row' => $locks];
        } finally {
            $a->rollBack();
        }
    }

    ProbeReport::observe('PRB-07', $engine, 'forms', $observed);

    // Row 4 is outside the counted group; whether it is locked depends on the plan and is recorded only.
    $counted = fn (string $form) => array_intersect_key($observed[$form]['blocks_share_read_of_row'], [1 => 0, 2 => 0, 3 => 0]);

    expect($observed['count_for_update']['count'])->toBe(['ok' => 3])
        ->and($counted('count_for_update'))->toBe([1 => true, 2 => true, 3 => true]);

    if (ProbeTargets::isMySql($engine)) {
        expect($observed['derived_table']['count'])->toBe(['ok' => 3])
            ->and($counted('derived_table'))->toBe([1 => true, 2 => true, 3 => true]);
    }
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-07');
