<?php

use Illuminate\Database\Connection;
use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeTargets;
use Tests\TestCase;

/**
 * PRB-08 -- the P5 scenario: a reference committed during the delete's lock wait (DB-3, DB-9).
 *
 * `LegacyRelationDeleteRules` locks the target FOR UPDATE, then looks for references with a
 * plain read. Its correctness argument is that the plain read is a new statement and so a
 * new snapshot -- true under READ COMMITTED, false under the MySQL family's default
 * REPEATABLE READ, where the transaction keeps the snapshot of its first read.
 *
 * The interleaving is driven step by step from one PHP process rather than with a real
 * lock wait: the deleting session reads first (taking its snapshot), the writer then
 * commits a reference under its share lock, and only then does the delete take its
 * FOR UPDATE lock -- which is exactly the state a delete is in when its lock wait ends.
 * The defect is the snapshot age, not the wait, so the outcome is the same and the probe
 * cannot hang.
 */
uses(TestCase::class)->group('probes');

afterEach(fn () => ProbeTargets::cleanup());
afterAll(fn () => ProbeReport::write());

/**
 * @return array{snapshot_read: int, locked_target: bool, plain_reference_read: int, locking_reference_read: int}
 */
function prb08Scenario(Connection $delete, Connection $writer): array
{
    $delete->statement('DELETE FROM probe_prb08_child');

    $delete->beginTransaction();

    try {
        // The delete's earlier work: any consistent read starts a REPEATABLE READ snapshot.
        $before = (int) $delete->scalar('SELECT COUNT(*) FROM probe_prb08_child WHERE ref = 1');

        $writer->transaction(function () use ($writer): void {
            $writer->select('SELECT id FROM probe_prb08_parent WHERE id = 1 LOCK IN SHARE MODE');
            $writer->insert('INSERT INTO probe_prb08_child (id, ref) VALUES (10, 1)');
        });

        $locked = $delete->select('SELECT id FROM probe_prb08_parent WHERE id = 1 FOR UPDATE') !== [];
        $plain = (int) $delete->scalar('SELECT COUNT(*) FROM probe_prb08_child WHERE ref = 1');
        $locking = (int) $delete->scalar('SELECT COUNT(*) FROM probe_prb08_child WHERE ref = 1 LOCK IN SHARE MODE');

        return [
            'snapshot_read' => $before,
            'locked_target' => $locked,
            'plain_reference_read' => $plain,
            'locking_reference_read' => $locking,
        ];
    } finally {
        $delete->rollBack();
    }
}

it('PRB-08 the plain reference read misses the reference under REPEATABLE READ and sees it under READ COMMITTED', function (string $engine): void {
    $readCommitted = ProbeTargets::connect($engine);
    $repeatableRead = ProbeTargets::connect($engine, 'rr', ['isolation_level' => 'REPEATABLE READ']);
    $writer = ProbeTargets::connect($engine, 'b');

    ProbeTargets::table($readCommitted, $engine, 'probe_prb08_parent', 'id INT PRIMARY KEY');
    ProbeTargets::table($readCommitted, $engine, 'probe_prb08_child', 'id INT PRIMARY KEY, ref INT NOT NULL');
    $readCommitted->insert('INSERT INTO probe_prb08_parent (id) VALUES (1)');

    $observed = [
        'repeatable_read' => prb08Scenario($repeatableRead, $writer),
        'read_committed' => prb08Scenario($readCommitted, $writer),
    ];

    ProbeReport::observe('PRB-08', $engine, 'scenario', $observed);

    expect($observed['repeatable_read'])->toBe([
        'snapshot_read' => 0,
        'locked_target' => true,
        'plain_reference_read' => 0,
        'locking_reference_read' => 1,
    ])->and($observed['read_committed'])->toBe([
        'snapshot_read' => 0,
        'locked_target' => true,
        'plain_reference_read' => 1,
        'locking_reference_read' => 1,
    ]);
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-08');
