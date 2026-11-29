<?php

use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeTargets;
use Tests\TestCase;

/**
 * PRB-19 -- the D10 audit rewrite inserts an object, not a quoted string (DB-14).
 *
 * The D10 SQL rewrites `acl.read` with
 * `JSON_SET(CASE ... END, '$."read"', JSON_OBJECT(...))`. On MariaDB a JSON value that
 * passes through a non-JSON expression loses its JSON-ness, and JSON_SET then stores the
 * text as a quoted string -- a corrupted ACL that reads back as "{\"public\": true}". This
 * pins the shape actually stored by an UPDATE, for the CASE in document position (the
 * D10 form, asserted) and in value position (recorded, so D10 never uses it unknowingly),
 * and how a SQL TRUE literal is stored (recorded).
 */
uses(TestCase::class)->group('probes');

afterEach(fn () => ProbeTargets::cleanup());
afterAll(fn () => ProbeReport::write());

it('PRB-19 JSON_SET over a CASE stores a JSON object', function (string $engine): void {
    $db = ProbeTargets::connect($engine);
    ProbeTargets::table($db, $engine, 'probe_prb19', 'id INT PRIMARY KEY, acl JSON NULL');

    $db->insert('INSERT INTO probe_prb19 (id, acl) VALUES (1, ?), (2, ?), (3, NULL), (4, ?), (5, ?)', [
        '{"read": {"users": [5]}, "write": {"roles": ["admin"]}}',
        '[]',
        '{"read": {"users": [5]}}',
        '{"read": {"users": [5]}}',
    ]);

    // DB-14b's D10 fence (docs/operations/UPGRADES.md, a08f9dd): form B on the type name.
    $documentCase = "CASE WHEN CAST(JSON_TYPE(acl) AS BINARY) = 'OBJECT' THEN acl ELSE JSON_OBJECT() END";
    $readObject = "JSON_OBJECT('public', JSON_EXTRACT('true', '$'), 'app_users', JSON_ARRAY(5, 7))";

    $updates = [
        'document_case' => ProbeReport::attempt(fn () => $db->update(
            "UPDATE probe_prb19 SET acl = JSON_SET({$documentCase}, '$.\"read\"', {$readObject}) WHERE id IN (1, 2, 3)"
        )),
        'value_case' => ProbeReport::attempt(fn () => $db->update(
            "UPDATE probe_prb19 SET acl = JSON_SET(acl, '$.\"read\"', CASE WHEN id = 4 THEN {$readObject} END) WHERE id = 4"
        )),
        'true_literal' => ProbeReport::attempt(fn () => $db->update(
            "UPDATE probe_prb19 SET acl = JSON_SET(acl, '$.\"read\"', JSON_OBJECT('public', TRUE)) WHERE id = 5"
        )),
    ];

    $stored = [];
    foreach ($db->select('SELECT id, CAST(acl AS CHAR) AS acl, JSON_TYPE(JSON_EXTRACT(acl, \'$."read"\')) AS read_type FROM probe_prb19 ORDER BY id') as $row) {
        $stored[(int) $row->id] = ['text' => $row->acl, 'read_type' => $row->read_type, 'decoded' => json_decode((string) $row->acl, true)];
    }

    ProbeReport::observe('PRB-19', $engine, 'updates', $updates);
    ProbeReport::observe('PRB-19', $engine, 'stored', $stored);

    $read = ['public' => true, 'app_users' => [5, 7]];

    expect($updates['document_case'])->toBe(['ok' => 3]);

    foreach ([1, 2, 3] as $id) {
        expect($stored[$id]['read_type'])->toBe('OBJECT', "row {$id}: acl.read type")
            ->and($stored[$id]['decoded']['read'] ?? null)->toBe($read, "row {$id}: acl.read decoded");
    }

    expect($stored[1]['decoded']['write'] ?? null)->toBe(['roles' => ['admin']]);
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-19');
