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

/*
 * DB-6 (MySqlFamilyRecordAclSql::anyValue, approved in the Wave 1 architecture review)
 * correlates JSON_TABLE to a CASE that mixes JSON-typed results with the text literal '[]':
 *
 *   values = CASE JSON_TYPE(k) WHEN 'ARRAY' THEN k
 *                              WHEN 'OBJECT' THEN COALESCE(JSON_EXTRACT(k, '$.*'), '[]')
 *                              ELSE '[]' END
 *   EXISTS (SELECT 1 FROM JSON_TABLE(values, '$[*]' COLUMNS (i FOR ORDINALITY)) AS acl_values
 *           WHERE <condition on JSON_EXTRACT(values, CONCAT('$[', acl_values.i - 1, ']'))>)
 *
 * This is that text, built the same way, for the id grant and the role grant.
 */
it('PRB-03 the DB-6 CASE document (JSON results mixed with the literal [] ) works in a correlated JSON_TABLE', function (string $engine): void {
    $db = ProbeTargets::connect($engine);
    ProbeTargets::table($db, $engine, 'probe_prb03b', 'id INT PRIMARY KEY, acl JSON NULL');

    // id => acl; the expectations below follow D2 (integers only for ids, exact strings for roles).
    $rows = [
        1 => '{"read": {"app_users": [5], "roles": ["editor"]}}',
        2 => '{"read": {"app_users": {"k": 5}, "roles": {"r": "editor"}}}',
        3 => '{"read": {"app_users": {}, "roles": {}}}',
        4 => '{"read": {"app_users": 5, "roles": "editor"}}',
        5 => '{"read": {"app_users": [5.0, "5"], "roles": ["Editor", "editor "]}}',
        6 => '{"read": {"app_users": null, "roles": null}}',
        7 => '{"read": 5}',
        8 => '[]',
        9 => null,
        10 => '{"read": {"app_users": [7, 5], "roles": [true, "viewer", "editor"]}}',
    ];
    foreach ($rows as $id => $acl) {
        $db->insert('INSERT INTO probe_prb03b (id, acl) VALUES (?, ?)', [$id, $acl]);
    }

    $anyValue = function (string $key, callable $condition): string {
        $entry = "JSON_EXTRACT(t.acl, '\$.\"read\".\"{$key}\"')";
        $values = "(CASE JSON_TYPE({$entry}) WHEN 'ARRAY' THEN {$entry} WHEN 'OBJECT' THEN COALESCE(JSON_EXTRACT({$entry}, '\$.*'), '[]') ELSE '[]' END)";
        $where = $condition("JSON_EXTRACT({$values}, CONCAT('\$[', acl_values.i - 1, ']'))");

        return "(EXISTS (SELECT 1 FROM JSON_TABLE({$values}, '\$[*]' COLUMNS (i FOR ORDINALITY)) AS acl_values WHERE {$where}))";
    };

    $idGrant = $anyValue('app_users', fn (string $v) => "JSON_TYPE({$v}) IN ('INTEGER', 'UNSIGNED INTEGER') AND CAST({$v} AS CHAR) = ?");
    $roleGrant = $anyValue('roles', fn (string $v) => "JSON_TYPE({$v}) = 'STRING' AND CAST(JSON_UNQUOTE({$v}) AS BINARY) = CAST(? AS BINARY)");

    $ids = fn (string $where, array $bindings) => ProbeReport::attempt(fn () => array_map('intval', array_column(
        $db->select("SELECT t.id FROM probe_prb03b t WHERE {$where} ORDER BY t.id", $bindings), 'id'
    )));

    $observed = [
        'id_grant' => $ids($idGrant, ['5']),
        'role_grant' => $ids($roleGrant, ['editor']),
        'either_count' => ProbeReport::attempt(fn () => (int) $db->scalar("SELECT COUNT(*) FROM probe_prb03b t WHERE ({$idGrant} OR {$roleGrant})", ['5', 'editor'])),
        'case_document_type' => ProbeReport::attempt(fn () => collect($db->select(
            "SELECT t.id, JSON_TYPE(CASE JSON_TYPE(JSON_EXTRACT(t.acl, '$.\"read\".\"app_users\"')) WHEN 'ARRAY' THEN JSON_EXTRACT(t.acl, '$.\"read\".\"app_users\"') "
            ."WHEN 'OBJECT' THEN COALESCE(JSON_EXTRACT(JSON_EXTRACT(t.acl, '$.\"read\".\"app_users\"'), '$.*'), '[]') ELSE '[]' END) AS type FROM probe_prb03b t ORDER BY t.id"
        ))->mapWithKeys(fn ($row) => [(int) $row->id => $row->type])->all()),
    ];

    foreach ($observed as $name => $value) {
        ProbeReport::observe('PRB-03', $engine, "db6_case_{$name}", $value);
    }

    expect($observed['id_grant'])->toBe(['ok' => [1, 2, 10]])
        ->and($observed['role_grant'])->toBe(['ok' => [1, 2, 10]])
        ->and($observed['either_count'])->toBe(['ok' => 3])
        ->and($observed['case_document_type']['ok'] ?? null)->toBe(array_fill_keys(range(1, 10), 'ARRAY'));
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-03');

/*
 * DB-7 (MySqlFamilySearchSql, 710b0c8) passes the same mixed CASE -- JSON results and the
 * literal '[]' -- into JSON_MERGE_PRESERVE to gather the hidden-field entries of a
 * principal, merges those merges again with '[]', and walks the result with a correlated
 * JSON_TABLE ... FOR ORDINALITY. These are its children(), merge() and element() texts for
 * an app user with id 5.
 */
it('PRB-03 the DB-7 JSON_MERGE_PRESERVE of mixed CASE documents gathers hidden entries per row', function (string $engine): void {
    $db = ProbeTargets::connect($engine);
    ProbeTargets::table($db, $engine, 'probe_prb03c', 'id INT PRIMARY KEY, acl JSON NULL');

    // id => [acl, the typed hidden entries DB-7 must gather for app user 5]
    $rows = [
        1 => ['{"field_access": {"hidden_fields": {"app_users": {"5": ["email", "phone"]}, "users": {"5": ["ssn"]}}}}', ['email', 'phone', 'ssn']],
        2 => ['{"field_access": {"hidden_fields": {"app_users": [null, null, null, null, null, ["name"]]}}}', ['name']],
        3 => ['{"field_access": {"hidden_fields": {"app_users": {"5": "email"}}}}', []],
        4 => ['{"field_access": {"hidden_fields": {"app_users": {"5": {"a": "x", "b": "y"}}}}}', ['x', 'y']],
        5 => ['{}', []],
        6 => [null, []],
        7 => ['{"field_access": {"hidden_fields": {"app_users": {"5": [7, 1.5, "f"]}}}}', [7, 1.5, 'f']],
        8 => ['{"field_access": {"hidden_fields": {"app_users": {"5": {}}, "users": {"5": []}}}}', []],
    ];
    foreach ($rows as $id => [$acl]) {
        $db->insert('INSERT INTO probe_prb03c (id, acl) VALUES (?, ?)', [$id, $acl]);
    }

    $map = '$."field_access"."hidden_fields"';
    $children = fn (string $entry) => "(CASE JSON_TYPE({$entry}) WHEN 'ARRAY' THEN {$entry} WHEN 'OBJECT' THEN COALESCE(JSON_EXTRACT({$entry}, '\$.*'), '[]') ELSE '[]' END)";
    $merge = fn (array $arrays) => "JSON_MERGE_PRESERVE('[]', ".implode(', ', $arrays).')';

    $typedParts = [];
    foreach (['app_users', 'users'] as $space) {
        $typedParts[] = $children("JSON_EXTRACT(t.acl, '{$map}.\"{$space}\".\"5\"')");
        $typedParts[] = $children("JSON_EXTRACT(t.acl, '{$map}.\"{$space}\"[5]')");
    }
    $typed = $merge($typedParts);
    $names = $merge([$typed, "'[]'"]);
    $element = "JSON_EXTRACT({$names}, CONCAT('\$[', hidden_names.i - 1, ']'))";
    $hides = "EXISTS (SELECT 1 FROM JSON_TABLE({$names}, '\$[*]' COLUMNS (i FOR ORDINALITY)) AS hidden_names "
        ."WHERE JSON_TYPE({$element}) = 'STRING' AND CAST(JSON_UNQUOTE({$element}) AS BINARY) = CAST(? AS BINARY))";

    $merged = ProbeReport::attempt(fn () => collect($db->select(
        "SELECT t.id, JSON_TYPE({$names}) AS type, CAST({$names} AS CHAR) AS merged FROM probe_prb03c t ORDER BY t.id"
    ))->mapWithKeys(fn ($row) => [(int) $row->id => ['type' => $row->type, 'merged' => json_decode((string) $row->merged, true)]])->all());

    $hiding = fn (string $name) => ProbeReport::attempt(fn () => array_map('intval', array_column(
        $db->select("SELECT t.id FROM probe_prb03c t WHERE {$hides} ORDER BY t.id", [$name]), 'id'
    )));

    $observed = [
        'merged' => $merged,
        'rows_hiding_email' => $hiding('email'),
        'rows_hiding_x' => $hiding('x'),
        'rows_hiding_f' => $hiding('f'),
    ];

    foreach ($observed as $name => $value) {
        ProbeReport::observe('PRB-03', $engine, "db7_merge_{$name}", $value);
    }

    expect($merged)->toHaveKey('ok')
        ->and($merged['ok'])->toBe(array_map(fn ($row) => ['type' => 'ARRAY', 'merged' => $row[1]], $rows))
        ->and($observed['rows_hiding_email'])->toBe(['ok' => [1]])
        ->and($observed['rows_hiding_x'])->toBe(['ok' => [4]])
        ->and($observed['rows_hiding_f'])->toBe(['ok' => [7]]);
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-03');
