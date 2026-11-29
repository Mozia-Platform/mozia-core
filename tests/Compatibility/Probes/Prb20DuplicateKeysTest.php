<?php

use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeTargets;
use Tests\TestCase;

/**
 * PRB-20 -- duplicate object keys (documentation only; DB-19).
 *
 * Core never writes duplicate keys (it writes json_encode output), but a document
 * imported or written by another client can carry them. MariaDB stores the text verbatim:
 * JSON_EXTRACT then answers with the FIRST occurrence while PHP's json_decode keeps the
 * LAST, so SQL and the PHP model could judge the same row differently. MySQL normalises
 * on write (last wins) and is recorded for comparison.
 */
uses(TestCase::class)->group('probes');

afterEach(fn () => ProbeTargets::cleanup());
afterAll(fn () => ProbeReport::write());

it('PRB-20 duplicate keys: SQL reads the first, PHP the last', function (string $engine): void {
    $db = ProbeTargets::connect($engine);
    ProbeTargets::table($db, $engine, 'probe_prb20', 'id INT PRIMARY KEY, doc JSON');

    $insert = ProbeReport::attempt(fn () => $db->insert('INSERT INTO probe_prb20 (id, doc) VALUES (1, ?)', ['{"a": 1, "a": 2}']));

    $row = isset($insert['ok'])
        ? (array) $db->selectOne('SELECT CAST(doc AS CHAR) AS text, JSON_EXTRACT(doc, \'$."a"\') AS sql_a, JSON_LENGTH(doc) AS length, JSON_VALID(doc) AS valid FROM probe_prb20 WHERE id = 1')
        : [];

    $observed = [
        'insert' => $insert,
        'stored' => $row['text'] ?? null,
        'sql_a' => $row['sql_a'] ?? null,
        'json_length' => isset($row['length']) ? (int) $row['length'] : null,
        'json_valid' => isset($row['valid']) ? (int) $row['valid'] : null,
        'php_a' => isset($row['text']) ? (json_decode((string) $row['text'], true)['a'] ?? null) : null,
    ];

    ProbeReport::observe('PRB-20', $engine, 'duplicate_keys', $observed);

    // MySQL is recorded only; this keeps the case from reading as risky there.
    expect($observed)->toHaveKey('stored');

    if (ProbeTargets::isMariaDb($engine)) {
        expect($insert)->toHaveKey('ok')
            ->and($observed['sql_a'])->toBe('1')
            ->and($observed['php_a'])->toBe(2);
    }
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-20');
