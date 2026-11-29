<?php

use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeTargets;
use Tests\TestCase;

/**
 * PRB-09 -- Laravel applies `isolation_level` and `timezone`, and which variable reports isolation (DB-3).
 *
 * The connection contract (4.7) relies on Laravel's MySqlConnector running
 * `SET SESSION TRANSACTION ISOLATION LEVEL ...` and `SET time_zone=...` for both the
 * `mysql` and `mariadb` drivers, and deployment-check reads the result back. The variable
 * it reads differs: MySQL 8 removed `tx_isolation`; MariaDB 10.11 has only `tx_isolation`;
 * MariaDB 11.1+ adds `transaction_isolation` as an alias. The vendor defaults are recorded
 * too, since the suite runs servers with no flags.
 */
uses(TestCase::class)->group('probes');

afterEach(fn () => ProbeTargets::cleanup());
afterAll(fn () => ProbeReport::write());

it('PRB-09 the connection options reach the session and are readable', function (string $engine): void {
    $contract = ProbeTargets::connect($engine);
    $repeatable = ProbeTargets::connect($engine, 'rr', ['isolation_level' => 'REPEATABLE READ']);

    $read = fn ($db, string $sql) => ProbeReport::attempt(fn () => $db->scalar($sql));

    $observed = [
        'session_transaction_isolation' => $read($contract, 'SELECT @@SESSION.transaction_isolation'),
        'session_tx_isolation' => $read($contract, 'SELECT @@SESSION.tx_isolation'),
        'rr_transaction_isolation' => $read($repeatable, 'SELECT @@SESSION.transaction_isolation'),
        'rr_tx_isolation' => $read($repeatable, 'SELECT @@SESSION.tx_isolation'),
        'global_transaction_isolation' => $read($contract, 'SELECT @@GLOBAL.transaction_isolation'),
        'global_tx_isolation' => $read($contract, 'SELECT @@GLOBAL.tx_isolation'),
        'session_time_zone' => $read($contract, 'SELECT @@SESSION.time_zone'),
        'global_time_zone' => $read($contract, 'SELECT @@GLOBAL.time_zone'),
        'system_time_zone' => $read($contract, 'SELECT @@system_time_zone'),
        'session_sql_mode' => $read($contract, 'SELECT @@SESSION.sql_mode'),
        'session_collation_connection' => $read($contract, 'SELECT @@SESSION.collation_connection'),
        'server_collation' => $read($contract, 'SELECT @@collation_server'),
        'server_charset' => $read($contract, 'SELECT @@character_set_server'),
        'default_storage_engine' => $read($contract, 'SELECT @@default_storage_engine'),
        'log_bin' => $read($contract, 'SELECT @@log_bin'),
        'binlog_format' => $read($contract, 'SELECT @@binlog_format'),
    ];

    foreach ($observed as $key => $value) {
        ProbeReport::observe('PRB-09', $engine, $key, $value);
    }

    $variable = $engine === 'mariadb1011' ? 'tx_isolation' : 'transaction_isolation';

    expect($observed["session_{$variable}"])->toBe(['ok' => 'READ-COMMITTED'])
        ->and($observed["rr_{$variable}"])->toBe(['ok' => 'REPEATABLE-READ'])
        ->and($observed['session_time_zone'])->toBe(['ok' => '+00:00'])
        ->and($observed['session_collation_connection'])->toBe(['ok' => ProbeTargets::binCollation($engine)])
        ->and($observed['session_sql_mode']['ok'] ?? '')->toContain('STRICT_TRANS_TABLES');

    if (ProbeTargets::isMySql($engine)) {
        expect($observed['session_tx_isolation']['error'] ?? null)->toBe(1193);
    }
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-09');
