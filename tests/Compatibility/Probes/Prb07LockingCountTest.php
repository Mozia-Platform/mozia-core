<?php

use Illuminate\Database\Connection;
use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeSql;
use Tests\Compatibility\ProbeTargets;
use Tests\TestCase;

/**
 * PRB-07 -- the collection-delete lock count on the MySQL family, as DB-8 takes it (contract 4.5, P9; DB-8).
 *
 * Mirrors MySqlFamilyLockingSql::lockForUpdateCount() (ProbeSql, 280cacc): instead of a
 * locking clause in a derived table, it locks in keyset chunks --
 * `... AND id > ? ORDER BY id LIMIT n FOR UPDATE`, repeated until a chunk comes back short
 * -- and counts the ids. The chunk size is LOCK_CHUNK (1000) in the code; here it is 2, so
 * five rows cross two chunk boundaries and four rows end on an exact multiple (one more,
 * empty, statement). The lock is only correct if every counted row ends up locked: a second
 * session's LOCK IN SHARE MODE read of each one must time out (1205) while the first
 * session holds its transaction. The pre-DB-8 single-statement forms are recorded only.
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

/** For each id, whether a second session's share-lock read of it blocks. */
function prb07Locks(Connection $b, array $ids): array
{
    $locks = [];

    foreach ($ids as $id) {
        $locks[$id] = prb07Blocked($b, 'SELECT id FROM probe_prb07 WHERE id = ? LOCK IN SHARE MODE', [$id]);
    }

    return $locks;
}

it('PRB-07 DB-8 keyset-chunk locking counts and locks every row of the collection', function (string $engine): void {
    $a = ProbeTargets::connect($engine);
    $b = ProbeTargets::connect($engine, 'b');
    ProbeTargets::table($a, $engine, 'probe_prb07', 'id INT PRIMARY KEY, grp INT NOT NULL, KEY probe_prb07_grp (grp, id)');
    // grp 1: five rows (chunks 2 + 2 + 1); grp 2: four rows (2 + 2 + an empty one); grp 3: outside both.
    $a->insert('INSERT INTO probe_prb07 (id, grp) VALUES (1, 1), (2, 1), (3, 1), (4, 1), (5, 1), (6, 2), (7, 2), (8, 2), (9, 2), (10, 3)');

    $observed = [];

    foreach ([1 => [1, 2, 3, 4, 5], 2 => [6, 7, 8, 9]] as $group => $members) {
        $a->beginTransaction();

        try {
            $result = ProbeReport::attempt(fn () => ProbeSql::lockForUpdateCount($a->table('probe_prb07')->where('grp', $group), 2));
            $observed["group_{$group}"] = [
                'result' => $result,
                'blocks_share_read_of_row' => isset($result['ok']) ? prb07Locks($b, [...$members, 10]) : [],
            ];
        } finally {
            $a->rollBack();
        }
    }

    // The pre-DB-8 single-statement forms, recorded for comparison only.
    $legacy = [];
    foreach ([
        'derived_table' => 'SELECT COUNT(*) AS n FROM (SELECT id FROM probe_prb07 WHERE grp = 1 ORDER BY id FOR UPDATE) t',
        'count_for_update' => 'SELECT COUNT(*) AS n FROM probe_prb07 WHERE grp = 1 FOR UPDATE',
    ] as $form => $sql) {
        $a->beginTransaction();

        try {
            $count = ProbeReport::attempt(fn () => (int) $a->scalar($sql));
            $legacy[$form] = ['count' => $count, 'blocks_share_read_of_row' => isset($count['ok']) ? prb07Locks($b, [1, 2, 3, 4, 5]) : []];
        } finally {
            $a->rollBack();
        }
    }

    ProbeReport::observe('PRB-07', $engine, 'mirrors', 'MySqlFamilyLockingSql::lockForUpdateCount() at '.ProbeSql::SOURCE.' (chunk 2)');
    ProbeReport::observe('PRB-07', $engine, 'keyset_chunks', $observed);
    ProbeReport::observe('PRB-07', $engine, 'legacy_forms', $legacy);

    // Row 10 is in neither group; whether it is locked depends on the plan and is recorded only.
    $members = fn (string $group) => array_diff_key($observed[$group]['blocks_share_read_of_row'], [10 => true]);

    expect($observed['group_1']['result'])->toBe(['ok' => ['count' => 5, 'statements' => 3]])
        ->and($members('group_1'))->toBe([1 => true, 2 => true, 3 => true, 4 => true, 5 => true])
        ->and($observed['group_2']['result'])->toBe(['ok' => ['count' => 4, 'statements' => 3]])
        ->and($members('group_2'))->toBe([6 => true, 7 => true, 8 => true, 9 => true]);
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-07');
