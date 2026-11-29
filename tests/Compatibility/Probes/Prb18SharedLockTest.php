<?php

use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeTargets;
use Tests\TestCase;

/**
 * PRB-18 -- Laravel's shared lock and SKIP LOCKED on the MySQL family (contract 3; DB-8, DB-9).
 *
 * Relation writes lock their targets with Laravel's `sharedLock()`, which the MySQL and
 * MariaDB grammars compile to `LOCK IN SHARE MODE`; a delete takes FOR UPDATE; queue and
 * retention work uses `FOR UPDATE SKIP LOCKED`. This pins that the grammar emits what we
 * expect, that share locks are compatible with each other, that a share lock blocks
 * FOR UPDATE (1205 after one second), and that SKIP LOCKED passes over the share-locked
 * row instead of waiting.
 */
uses(TestCase::class)->group('probes');

afterEach(fn () => ProbeTargets::cleanup());
afterAll(fn () => ProbeReport::write());

it('PRB-18 LOCK IN SHARE MODE and FOR UPDATE SKIP LOCKED are accepted and conflict as expected', function (string $engine): void {
    $a = ProbeTargets::connect($engine);
    $b = ProbeTargets::connect($engine, 'b');
    ProbeTargets::table($a, $engine, 'probe_prb18', 'id INT PRIMARY KEY, v INT NOT NULL');
    $a->insert('INSERT INTO probe_prb18 (id, v) VALUES (1, 0), (2, 0), (3, 0)');

    $grammar = [
        'shared' => $a->table('probe_prb18')->where('id', 1)->sharedLock()->toSql(),
        'update' => $a->table('probe_prb18')->where('id', 1)->lockForUpdate()->toSql(),
    ];

    $b->statement('SET SESSION innodb_lock_wait_timeout = 1');
    $inB = function (callable $query) use ($b): array {
        $b->beginTransaction();

        try {
            return ProbeReport::attempt($query);
        } finally {
            $b->rollBack();
        }
    };

    $a->beginTransaction();

    try {
        $held = $a->table('probe_prb18')->where('id', 1)->sharedLock()->pluck('id')->all();

        $observed = [
            'grammar' => $grammar,
            'a_holds_share_lock_on' => $held,
            'b_share_lock' => $inB(fn () => $b->table('probe_prb18')->where('id', 1)->sharedLock()->pluck('id')->all()),
            'b_for_update' => $inB(fn () => $b->table('probe_prb18')->where('id', 1)->lockForUpdate()->pluck('id')->all()),
            'b_skip_locked' => $inB(fn () => array_map('intval', array_column(
                $b->select('SELECT id FROM probe_prb18 WHERE id IN (1, 2, 3) ORDER BY id FOR UPDATE SKIP LOCKED'), 'id'
            ))),
            'b_plain_read' => $inB(fn () => array_map('intval', array_column($b->select('SELECT id FROM probe_prb18 ORDER BY id'), 'id'))),
        ];
    } finally {
        $a->rollBack();
    }

    ProbeReport::observe('PRB-18', $engine, 'locks', $observed);

    expect($grammar['shared'])->toEndWith('lock in share mode')
        ->and($grammar['update'])->toEndWith('for update')
        ->and(array_map('intval', $held))->toBe([1])
        ->and(array_map('intval', $observed['b_share_lock']['ok'] ?? []))->toBe([1])
        ->and($observed['b_for_update']['error'] ?? null)->toBe(1205)
        ->and($observed['b_skip_locked'])->toBe(['ok' => [2, 3]])
        ->and($observed['b_plain_read'])->toBe(['ok' => [1, 2, 3]]);
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-18');
