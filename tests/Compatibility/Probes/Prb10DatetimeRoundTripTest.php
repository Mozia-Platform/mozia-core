<?php

use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeTargets;
use Tests\TestCase;

/**
 * PRB-10 -- DATETIME round-trips and UTC defaults (contract 4.8, D6; DB-10).
 *
 * D6 maps every Laravel timestamp column to DATETIME on the MySQL family because
 * TIMESTAMP ends in 2038 and converts through the session time zone. This pins that a
 * DATETIME stores exactly what it is given -- past 2038, and a wall-clock time that does
 * not exist in a DST zone -- and that `DEFAULT CURRENT_TIMESTAMP` on a DATETIME is UTC
 * under the contract's `+00:00` session. The TIMESTAMP behaviour is recorded for contrast.
 */
uses(TestCase::class)->group('probes');

afterEach(fn () => ProbeTargets::cleanup());
afterAll(fn () => ProbeReport::write());

it('PRB-10 DATETIME keeps the written value and defaults to UTC', function (string $engine): void {
    $db = ProbeTargets::connect($engine);
    ProbeTargets::table($db, $engine, 'probe_prb10',
        'id INT PRIMARY KEY, at DATETIME NULL, created DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, legacy TIMESTAMP NULL');

    $values = [
        1 => '2040-01-01 00:00:00',
        2 => '2026-03-29 02:30:00', // absent in Europe/Berlin (DST gap)
        3 => '2026-03-08 02:30:00', // absent in America/New_York (DST gap)
        4 => '1969-12-31 23:59:59',
    ];

    foreach ($values as $id => $value) {
        $db->insert('INSERT INTO probe_prb10 (id, at) VALUES (?, ?)', [$id, $value]);
    }

    $readBack = [];
    foreach ($values as $id => $value) {
        $readBack[$value] = $db->scalar('SELECT at FROM probe_prb10 WHERE id = ?', [$id]);
    }

    $defaultSkew = (int) $db->scalar('SELECT ABS(TIMESTAMPDIFF(SECOND, created, UTC_TIMESTAMP())) FROM probe_prb10 WHERE id = 1');

    // A named zone needs the server's time zone tables; recorded, not required.
    $namedZone = ProbeReport::attempt(function () use ($db) {
        $db->statement("SET time_zone = 'Europe/Berlin'");
        $value = $db->scalar('SELECT at FROM probe_prb10 WHERE id = 2');
        $db->statement("SET time_zone = '+00:00'");

        return $value;
    });

    $timestamp2040 = ProbeReport::attempt(fn () => $db->update("UPDATE probe_prb10 SET legacy = '2040-01-01 00:00:00' WHERE id = 1"));

    ProbeReport::observe('PRB-10', $engine, 'read_back', $readBack);
    ProbeReport::observe('PRB-10', $engine, 'default_skew_seconds', $defaultSkew);
    ProbeReport::observe('PRB-10', $engine, 'datetime_under_europe_berlin', $namedZone);
    ProbeReport::observe('PRB-10', $engine, 'timestamp_2040', $timestamp2040);

    expect($readBack)->toBe(array_combine($values, $values))
        ->and($defaultSkew)->toBeLessThanOrEqual(5);
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-10');
