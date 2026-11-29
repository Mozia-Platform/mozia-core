<?php

use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeTargets;
use Tests\TestCase;

/**
 * PRB-01 -- quoted JSON path members (contract 4.1, P2; used by DB-4).
 *
 * The 1.2.0 `textPath` quotes every member (`$."10"."a"`) because R6 made digit-first keys
 * first-class. This pins that the quoted form reaches digit-only and digit-first keys on
 * the MySQL family, and that MySQL refuses the unquoted `$.10` with 3143 -- the defect the
 * quoting removes. MariaDB's answer to the unquoted form is recorded, not assumed.
 */
uses(TestCase::class)->group('probes');

afterEach(fn () => ProbeTargets::cleanup());
afterAll(fn () => ProbeReport::write());

it('PRB-01 quoted members reach digit-only and digit-first keys', function (string $engine): void {
    $db = ProbeTargets::connect($engine);
    ProbeTargets::table($db, $engine, 'probe_prb01', 'id INT PRIMARY KEY, doc JSON');
    $db->insert('INSERT INTO probe_prb01 (id, doc) VALUES (1, ?)', [
        json_encode(['10' => ['a' => 'ten-a'], '9lives' => 'cat', 'a' => ['b' => 'ab']]),
    ]);

    $read = fn (string $path) => ProbeReport::attempt(
        fn () => $db->scalar("SELECT JSON_UNQUOTE(JSON_EXTRACT(doc, '{$path}')) FROM probe_prb01 WHERE id = 1")
    );

    $observed = [
        'quoted_10_a' => $read('$."10"."a"'),
        'quoted_9lives' => $read('$."9lives"'),
        'quoted_a_b' => $read('$."a"."b"'),
        'unquoted_10' => $read('$.10'),
        'unquoted_9lives' => $read('$.9lives'),
        'unquoted_a_b' => $read('$.a.b'),
    ];

    foreach ($observed as $key => $value) {
        ProbeReport::observe('PRB-01', $engine, $key, $value);
    }

    expect($observed['quoted_10_a'])->toBe(['ok' => 'ten-a'])
        ->and($observed['quoted_9lives'])->toBe(['ok' => 'cat'])
        ->and($observed['quoted_a_b'])->toBe(['ok' => 'ab']);

    if (ProbeTargets::isMySql($engine)) {
        expect($observed['unquoted_10']['error'] ?? null)->toBe(3143);
    }
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-01');
