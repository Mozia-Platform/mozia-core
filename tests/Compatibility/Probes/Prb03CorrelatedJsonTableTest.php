<?php

use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeSql;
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

    // The idiom every dialect method uses (contract 4.12): ordinality with re-extraction
    // (rule 7) and the type name compared as bytes (form B).
    $list = 'JSON_EXTRACT(t.acl, \'$."read"."app_users"\')';
    $element = "JSON_EXTRACT({$list}, CONCAT('$[', g.i - 1, ']'))";
    $exists = "EXISTS (SELECT 1 FROM JSON_TABLE({$list}, '$[*]' COLUMNS (i FOR ORDINALITY)) g "
        ."WHERE CAST(JSON_TYPE({$element}) AS BINARY) IN ('INTEGER', 'UNSIGNED INTEGER') AND CAST({$element} AS CHAR) = ?)";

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
 * DB-6 (MySqlFamilyRecordAclSql::anyValue(), after DB-6c: contract 4.12 forms B and J)
 * correlates JSON_TABLE to a CASE document:
 *
 *   values = CASE CAST(JSON_TYPE(k) AS BINARY) WHEN 'ARRAY' THEN k
 *                 WHEN 'OBJECT' THEN COALESCE(JSON_EXTRACT(k, '$.*'), JSON_ARRAY())
 *                 ELSE JSON_ARRAY() END
 *   EXISTS (SELECT 1 FROM JSON_TABLE(values, '$[*]' COLUMNS (i FOR ORDINALITY)) AS acl_values
 *           WHERE <condition on JSON_EXTRACT(values, CONCAT('$[', acl_values.i - 1, ']'))>)
 *
 * The grants are the ProbeSql copies (a08f9dd), for the id grant and the role grant.
 */
it('PRB-03 the DB-6 CASE document works in a correlated JSON_TABLE', function (string $engine): void {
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

    // MySqlFamilyRecordAclSql::principalIdGrant() / roleGrant() / anyValue() (ProbeSql, 280cacc).
    $idGrantFragment = ProbeSql::principalIdGrant('t.acl', 'app_users', 5);
    $roleGrantFragment = ProbeSql::roleGrant('t.acl', 'editor');
    $idGrant = $idGrantFragment->sql;
    $roleGrant = $roleGrantFragment->sql;

    $ids = fn (string $where, array $bindings) => ProbeReport::attempt(fn () => array_map('intval', array_column(
        $db->select("SELECT t.id FROM probe_prb03b t WHERE {$where} ORDER BY t.id", $bindings), 'id'
    )));

    $observed = [
        'id_grant' => $ids($idGrant, $idGrantFragment->bindings),
        'role_grant' => $ids($roleGrant, $roleGrantFragment->bindings),
        'either_count' => ProbeReport::attempt(fn () => (int) $db->scalar(
            "SELECT COUNT(*) FROM probe_prb03b t WHERE ({$idGrant} OR {$roleGrant})",
            [...$idGrantFragment->bindings, ...$roleGrantFragment->bindings]
        )),
        'case_document_type' => ProbeReport::attempt(fn () => collect($db->select(
            // anyValue()'s values document (forms B and J), read for its type only.
            "SELECT t.id, JSON_TYPE(CASE CAST(JSON_TYPE(JSON_EXTRACT(t.acl, '$.\"read\".\"app_users\"')) AS BINARY) WHEN 'ARRAY' THEN JSON_EXTRACT(t.acl, '$.\"read\".\"app_users\"') "
            ."WHEN 'OBJECT' THEN COALESCE(JSON_EXTRACT(JSON_EXTRACT(t.acl, '$.\"read\".\"app_users\"'), '$.*'), JSON_ARRAY()) ELSE JSON_ARRAY() END) AS type FROM probe_prb03b t ORDER BY t.id"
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
 * DB-7 gathers a principal's hidden-field entries with JSON_MERGE_PRESERVE(JSON_ARRAY(), ...)
 * over children() (forms B and J after DB-7c), as MySqlFamilySearchSql::hiddenEntries() does
 * for an app user (id 5: the object key "5" and list index [5], in its typed space and in
 * `users`), merges that with the untyped JSON_ARRAY() as visibleTermMatch() does, and walks
 * it with a correlated JSON_TABLE ... FOR ORDINALITY in fieldsMatch(data, names).
 * children(), merge(), element() and fieldsMatch() are the ProbeSql copies at a08f9dd.
 */
it('PRB-03 the DB-7 JSON_MERGE_PRESERVE of CASE documents gathers hidden entries and redacts per row', function (string $engine): void {
    $db = ProbeTargets::connect($engine);
    ProbeTargets::table($db, $engine, 'probe_prb03c', 'id INT PRIMARY KEY, acl JSON NULL, data JSON NOT NULL');
    $family = ProbeTargets::isMySql($engine) ? 'mysql' : 'mariadb';

    // Each top-level key holds a term found nowhere else, so a match on that term proves the key is visible.
    $data = json_encode(['email' => 'mailterm', 'phone' => 'phoneterm', 'x' => 'xterm', 'f' => 'fterm', 'note' => 'noteterm']);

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
        $db->insert('INSERT INTO probe_prb03c (id, acl, data) VALUES (?, ?, ?)', [$id, $acl, $data]);
    }

    $map = '$."field_access"."hidden_fields"';
    $typedParts = [];
    foreach (['app_users', 'users'] as $space) {
        $typedParts[] = ProbeSql::children("JSON_EXTRACT(t.acl, '{$map}.\"{$space}\".\"5\"')");
        $typedParts[] = ProbeSql::children("JSON_EXTRACT(t.acl, '{$map}.\"{$space}\"[5]')");
    }
    $typed = ProbeSql::merge($typedParts);
    // visibleTermMatch() merges [typed, untyped]; for an app user, untyped is JSON_ARRAY() (form J).
    $names = ProbeSql::merge([$typed, 'JSON_ARRAY()']);
    $redacted = ProbeSql::fieldsMatch('t.data', $names, $family);

    $merged = ProbeReport::attempt(fn () => collect($db->select(
        "SELECT t.id, JSON_TYPE({$names}) AS type, CAST({$names} AS CHAR) AS merged FROM probe_prb03c t ORDER BY t.id"
    ))->mapWithKeys(fn ($row) => [(int) $row->id => ['type' => $row->type, 'merged' => json_decode((string) $row->merged, true)]])->all());

    $visibleTo = fn (string $term) => ProbeReport::attempt(fn () => array_map('intval', array_column(
        $db->select("SELECT t.id FROM probe_prb03c t WHERE {$redacted} ORDER BY t.id", [ProbeSql::likePattern($term), ProbeSql::likePattern($term)]), 'id'
    )));

    $observed = [
        'merged' => $merged,
        'rows_matching_mailterm' => $visibleTo('mailterm'),
        'rows_matching_xterm' => $visibleTo('xterm'),
        'rows_matching_fterm' => $visibleTo('fterm'),
        'rows_matching_noteterm' => $visibleTo('noteterm'),
    ];

    foreach ($observed as $name => $value) {
        ProbeReport::observe('PRB-03', $engine, "db7_merge_{$name}", $value);
    }

    $all = array_keys($rows);
    $except = fn (int ...$hidden) => array_values(array_diff($all, $hidden));

    expect($merged)->toHaveKey('ok')
        ->and($merged['ok'])->toBe(array_map(fn ($row) => ['type' => 'ARRAY', 'merged' => $row[1]], $rows))
        ->and($observed['rows_matching_mailterm'])->toBe(['ok' => $except(1)])
        ->and($observed['rows_matching_xterm'])->toBe(['ok' => $except(4)])
        ->and($observed['rows_matching_fterm'])->toBe(['ok' => $except(7)])
        ->and($observed['rows_matching_noteterm'])->toBe(['ok' => $all]);
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-03');
