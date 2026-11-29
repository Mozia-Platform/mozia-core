<?php

use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeTargets;
use Tests\TestCase;

/**
 * PRB-04 -- `JSON_EXTRACT(obj, '$.*')` yields an array of member values (contract 4.3; DB-6, DB-7).
 *
 * Object-form grants (`"app_users": {"x": 5}`) are read by turning the object into the list
 * of its values and feeding that to JSON_TABLE. That is only sound if the wildcard always
 * wraps -- also for a one-member object -- and never flattens a member that is itself an
 * array. The second test runs the complete `principalIdGrant` expression of contract 4.3
 * over every grant shape the D2 rules name, including the malformed ones that must fail
 * closed.
 */
uses(TestCase::class)->group('probes');

afterEach(fn () => ProbeTargets::cleanup());
afterAll(fn () => ProbeReport::write());

it('PRB-04 the object wildcard wraps member values in an array', function (string $engine): void {
    $db = ProbeTargets::connect($engine);

    $cases = [
        'three_members' => '{"x": 5, "y": [1, 2], "z": "s"}',
        'one_member' => '{"x": 5}',
        'array_member' => '{"x": [5, 7]}',
        'empty_object' => '{}',
    ];

    $observed = [];

    foreach ($cases as $key => $doc) {
        $row = (array) $db->selectOne(
            "SELECT JSON_TYPE(JSON_EXTRACT(?, '$.*')) AS type, JSON_LENGTH(JSON_EXTRACT(?, '$.*')) AS length, "
            ."JSON_EXTRACT(?, '$.*') AS value",
            [$doc, $doc, $doc]
        );
        $decoded = $row['value'] === null ? null : json_decode((string) $row['value'], true);

        $observed[$key] = [
            'type' => $row['type'],
            'length' => $row['length'] === null ? null : (int) $row['length'],
            'value' => $row['value'],
            'members_sorted' => is_array($decoded) ? collect($decoded)->map(fn ($v) => json_encode($v))->sort()->values()->all() : null,
        ];
    }

    ProbeReport::observe('PRB-04', $engine, 'wildcard', $observed);

    expect($observed['three_members']['type'])->toBe('ARRAY')
        ->and($observed['three_members']['members_sorted'])->toBe(['"s"', '5', '[1,2]'])
        ->and($observed['one_member']['type'])->toBe('ARRAY')
        ->and($observed['one_member']['members_sorted'])->toBe(['5'])
        ->and($observed['array_member']['members_sorted'])->toBe(['[5,7]'])
        ->and($observed['empty_object']['value'])->toBeNull();
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-04');

it('PRB-04 the contract principalIdGrant expression selects exactly the integer grants', function (string $engine): void {
    $db = ProbeTargets::connect($engine);
    ProbeTargets::table($db, $engine, 'probe_prb04', 'id INT PRIMARY KEY, acl JSON');

    // id => [acl, grants principal 5 under the D2 rules]
    $rows = [
        1 => ['{"read": {"app_users": [5]}}', true],
        2 => ['{"read": {"app_users": {"k": 5}}}', true],
        3 => ['{"read": {"app_users": {"a": 7, "b": 5}}}', true],
        4 => ['{"read": {"app_users": [5.0]}}', false],
        5 => ['{"read": {"app_users": ["5"]}}', false],
        6 => ['{"read": {"app_users": 5}}', false],
        7 => ['{"read": {"app_users": {"k": [5]}}}', false],
        8 => ['{"read": {"app_users": [true, 1, 50, 15]}}', false],
        9 => ['{"read": 5}', false],
        10 => ['{"read": {"app_users": {}}}', false],
        11 => ['{"read": {"app_users": null}}', false],
        12 => ['{"read": {"app_users": [[5]]}}', false],
        13 => ['{"read": {"app_users": [7, 5]}}', true],
        14 => ['{"read": {"app_users": {"k": 5.0}}}', false],
    ];

    foreach ($rows as $id => [$acl]) {
        $db->insert('INSERT INTO probe_prb04 (id, acl) VALUES (?, ?)', [$id, $acl]);
    }

    $k = 'JSON_EXTRACT(t.acl, \'$."read"."app_users"\')';
    $values = "CASE JSON_TYPE({$k}) WHEN 'ARRAY' THEN {$k} WHEN 'OBJECT' THEN JSON_EXTRACT({$k}, '$.*') ELSE '[]' END";
    $grant = "EXISTS (SELECT 1 FROM JSON_TABLE({$values}, '$[*]' COLUMNS (v JSON PATH '$')) g "
        ."WHERE JSON_TYPE(g.v) IN ('INTEGER', 'UNSIGNED INTEGER') AND CAST(g.v AS CHAR) = ?)";

    $result = ProbeReport::attempt(fn () => array_map('intval', array_column(
        $db->select("SELECT t.id FROM probe_prb04 t WHERE {$grant} ORDER BY t.id", ['5']), 'id'
    )));

    ProbeReport::observe('PRB-04', $engine, 'principal_id_grant', $result);

    $expected = array_keys(array_filter($rows, fn ($row) => $row[1]));
    sort($expected);

    expect($result)->toBe(['ok' => $expected]);
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-04');
