<?php

use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeTargets;
use Tests\TestCase;

/**
 * PRB-24 -- PostgreSQL facts the D4 sort and the D1 search rely on (contract 4.1, 4.4; DB-4, DB-7, ruling Q2).
 *
 *  - `COLLATE "C"` orders the D4 sort fixture in byte order (the [PG-CHANGE D4] key);
 *  - `pg_collation` has `und-x-icu` on cimg/postgres:16.15 (Q2: use it for `lower()` if so);
 *  - `jsonb_path_query(v, 'strict $.**{0 to last}')` includes level 0, so a top-level
 *    string value is searched as well as nested ones.
 * The database's locale provider, collation and ctype are recorded.
 */
uses(TestCase::class)->group('probes');

afterEach(fn () => ProbeTargets::cleanup());
afterAll(fn () => ProbeReport::write());

it('PRB-24 C ordering, the ICU collation and level-0 path queries on PostgreSQL', function (string $engine): void {
    $db = ProbeTargets::connect($engine);
    ProbeTargets::table($db, $engine, 'probe_prb24', 'id INT PRIMARY KEY, data jsonb NOT NULL');

    // The same fixture PRB-11 sorts with the MySQL-family binary casts.
    $fixture = ProbeTargets::BYTE_ORDER_FIXTURE;
    foreach ($fixture as $i => $s) {
        $db->insert('INSERT INTO probe_prb24 (id, data) VALUES (?, ?)', [$i + 1, json_encode(['s' => $s])]);
    }

    $byteOrder = $fixture;
    sort($byteOrder, SORT_STRING);

    $database = (array) $db->selectOne(
        'SELECT datlocprovider, datcollate, datctype, pg_encoding_to_char(encoding) AS encoding FROM pg_database WHERE datname = current_database()'
    );

    $levelZero = fn (string $doc) => array_map(fn ($row) => $row->s, $db->select(
        "SELECT v #>> '{}' AS s FROM jsonb_path_query(CAST(? AS jsonb), 'strict $.**{0 to last}') AS v WHERE jsonb_typeof(v) = 'string' ORDER BY 1",
        [$doc]
    ));

    $observed = [
        'database' => $database,
        'c_order' => array_column($db->select('SELECT data->>\'s\' AS s FROM probe_prb24 ORDER BY (data->>\'s\') COLLATE "C", id'), 's'),
        'default_order' => array_column($db->select('SELECT data->>\'s\' AS s FROM probe_prb24 ORDER BY data->>\'s\', id'), 's'),
        'icu_collations' => array_column($db->select("SELECT collname FROM pg_collation WHERE collname IN ('und-x-icu', 'en-x-icu', 'en-US-x-icu') ORDER BY 1"), 'collname'),
        'icu_order' => ProbeReport::attempt(fn () => array_column($db->select('SELECT data->>\'s\' AS s FROM probe_prb24 ORDER BY (data->>\'s\') COLLATE "und-x-icu", id'), 's')),
        'path_top_level_string' => $levelZero('"top"'),
        'path_nested' => $levelZero('{"a": "x", "b": ["y", {"c": "z"}], "n": 5, "t": true}'),
        'path_array' => $levelZero('["p", ["q"]]'),
    ];

    foreach ($observed as $key => $value) {
        ProbeReport::observe('PRB-24', $engine, $key, $value);
    }

    expect($observed['c_order'])->toBe($byteOrder)
        ->and($observed['icu_collations'])->toContain('und-x-icu')
        ->and($observed['path_top_level_string'])->toBe(['top'])
        ->and($observed['path_nested'])->toBe(['x', 'y', 'z'])
        ->and($observed['path_array'])->toBe(['p', 'q']);
})->with(['pgsql'])->group('PRB-24');
