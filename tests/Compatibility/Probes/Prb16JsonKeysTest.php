<?php

use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeTargets;
use Tests\TestCase;

/**
 * PRB-16 -- top-level key names through JSON_KEYS and JSON_TABLE, and back into a path (contract 4.4; DB-7).
 *
 * Search option M1 enumerates the top-level keys of `data` with
 * `JSON_TABLE(COALESCE(JSON_KEYS(data), '[]'), '$[*]' COLUMNS (k JSON PATH '$'))`, matches
 * the key name, and reads the field's value back with
 * `JSON_EXTRACT(data, CONCAT('$.', JSON_QUOTE(<key>)))`. That is sound only if a
 * non-object has no keys (NULL), key names keep their full length (a key may be far
 * longer than 255 bytes), and every key -- quotes, dots, non-ASCII, empty -- survives the
 * JSON_QUOTE path round trip. VARCHAR(255) truncation is recorded for contrast.
 */
uses(TestCase::class)->group('probes');

afterEach(fn () => ProbeTargets::cleanup());
afterAll(fn () => ProbeReport::write());

it('PRB-16 every top-level key is enumerated in full and round-trips through a quoted path', function (string $engine): void {
    $db = ProbeTargets::connect($engine);
    ProbeTargets::table($db, $engine, 'probe_prb16', 'id INT PRIMARY KEY, data JSON');

    $nonObjects = [];
    foreach (['[1, 2]' => 'array', '5' => 'number', '"s"' => 'string', 'null' => 'null', 'true' => 'boolean', '{}' => 'empty_object'] as $doc => $label) {
        $nonObjects[$label] = ProbeReport::attempt(fn () => $db->scalar('SELECT JSON_KEYS(?)', [$doc]));
    }

    $long = str_repeat('k', 300);
    $data = [
        $long => 'long',
        'with"quote' => 'quote',
        'with.dot' => 'dot',
        'ключ' => 'cyrillic',
        '😀' => 'emoji',
        'with space' => 'space',
        '' => 'empty',
        '$' => 'dollar',
        '*' => 'star',
        'back\\slash' => 'backslash',
        '10' => 'digits',
        "line\nbreak" => 'newline',
    ];
    $db->insert('INSERT INTO probe_prb16 (id, data) VALUES (1, ?)', [json_encode($data)]);

    $enumerated = ProbeReport::attempt(fn () => collect($db->select(
        'SELECT JSON_UNQUOTE(g.k) AS name, CHAR_LENGTH(JSON_UNQUOTE(g.k)) AS length, '
        ."JSON_UNQUOTE(JSON_EXTRACT(t.data, CONCAT('$.', JSON_QUOTE(JSON_UNQUOTE(g.k))))) AS value "
        ."FROM probe_prb16 t, JSON_TABLE(COALESCE(JSON_KEYS(t.data), '[]'), '$[*]' COLUMNS (k JSON PATH '$')) g WHERE t.id = 1"
    ))->mapWithKeys(fn ($row) => [(string) $row->name => ['length' => (int) $row->length, 'value' => $row->value]])->all());

    $varchar = ProbeReport::attempt(fn () => array_map('intval', array_column($db->select(
        "SELECT CHAR_LENGTH(g.k) AS length FROM probe_prb16 t, JSON_TABLE(JSON_KEYS(t.data), '$[*]' COLUMNS (k VARCHAR(255) PATH '$')) g WHERE t.id = 1"
    ), 'length')));

    ProbeReport::observe('PRB-16', $engine, 'json_keys_non_objects', $nonObjects);
    ProbeReport::observe('PRB-16', $engine, 'enumerated', $enumerated);
    ProbeReport::observe('PRB-16', $engine, 'varchar255_lengths', $varchar);

    $expected = collect($data)->mapWithKeys(fn ($value, $key) => [(string) $key => ['length' => mb_strlen((string) $key), 'value' => $value]])->all();
    ksort($expected, SORT_STRING);
    $got = $enumerated['ok'] ?? $enumerated;
    is_array($got) && ksort($got, SORT_STRING);

    expect(array_map(fn ($r) => $r['ok'] ?? $r, $nonObjects))->toBe([
        'array' => null, 'number' => null, 'string' => null, 'null' => null, 'boolean' => null, 'empty_object' => '[]',
    ])->and($got)->toBe($expected);
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-16');
