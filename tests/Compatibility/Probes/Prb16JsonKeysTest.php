<?php

use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeSql;
use Tests\Compatibility\ProbeTargets;
use Tests\TestCase;

/**
 * PRB-16 -- top-level key names through JSON_KEYS and JSON_TABLE, and back into a path (contract 4.4; DB-7).
 *
 * Mirrors the key walk of MySqlFamilySearchSql::fieldsMatch() (a08f9dd): the top-level keys
 * of `data` are `COALESCE(JSON_KEYS(data), JSON_ARRAY())`, walked by JSON_TABLE ... FOR
 * ORDINALITY and read back with `JSON_UNQUOTE(JSON_EXTRACT(<keys>, CONCAT('$[', i - 1, ']')))`;
 * the field's value is `JSON_EXTRACT(data, CONCAT('$.', CONVERT(JSON_QUOTE(<key>) USING
 * utf8mb4) COLLATE utf8mb4_bin))` (contract 4.12 form T). The keys are
 * written as Core writes them (json_encode: non-ASCII keys as escapes, kept verbatim by
 * MariaDB). That is sound only if a
 * non-object has no keys (NULL), key names keep their full length (a key may be far
 * longer than 255 bytes), and every key -- quotes, dots, non-ASCII, empty -- survives the
 * JSON_QUOTE path round trip. The older JSON PATH column form and VARCHAR(255) truncation
 * are recorded for contrast.
 */
uses(TestCase::class)->group('probes');

afterEach(fn () => ProbeTargets::cleanup());
afterAll(fn () => ProbeReport::write());

it('PRB-16 every top-level key is enumerated in full and round-trips through a quoted path', function (string $engine): void {
    $db = ProbeTargets::connect($engine);
    ProbeTargets::table($db, $engine, 'probe_prb16', 'id INT PRIMARY KEY, data JSON');

    // JSON_KEYS over a JSON column, as Core calls it (a bound string is not JSON to MySQL: 3146, run 173).
    // PHP turns the array key '5' into int 5, which binds as an integer that MySQL's JSON column
    // refuses (3140, run 175): bind the document as a string.
    $nonObjects = [];
    $id = 100;
    foreach (['[1, 2]' => 'array', '5' => 'number', '"s"' => 'string', 'null' => 'null', 'true' => 'boolean', '{}' => 'empty_object'] as $doc => $label) {
        $db->insert('INSERT INTO probe_prb16 (id, data) VALUES (?, ?)', [++$id, (string) $doc]);
        $nonObjects[$label] = ProbeReport::attempt(fn () => $db->scalar('SELECT JSON_KEYS(data) FROM probe_prb16 WHERE id = ?', [$id]));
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
    // As Core writes it: json_encode with default flags, so the non-ASCII keys are \u escapes.
    $inserted = json_encode($data);
    $db->insert('INSERT INTO probe_prb16 (id, data) VALUES (1, ?)', [$inserted]);
    $escape = '/'.preg_quote(chr(92), '/').'u[0-9a-fA-F]{4}/';

    // The key walk of MySqlFamilySearchSql::fieldsMatch() (a08f9dd, after DB-7c), with t.data
    // as $data: $keys (form J), $key and $value (form T on the quoted path) exactly as it builds them.
    $keys = 'COALESCE(JSON_KEYS(t.data), JSON_ARRAY())';
    $key = "JSON_UNQUOTE(JSON_EXTRACT({$keys}, CONCAT('\$[', search_keys.i - 1, ']')))";
    $value = "JSON_EXTRACT(t.data, CONCAT('\$.', CONVERT(JSON_QUOTE({$key}) USING utf8mb4) COLLATE utf8mb4_bin))";

    $enumerated = ProbeReport::attempt(fn () => collect($db->select(
        "SELECT {$key} AS name, CHAR_LENGTH({$key}) AS length, JSON_UNQUOTE({$value}) AS value "
        ."FROM probe_prb16 t, JSON_TABLE({$keys}, '\$[*]' COLUMNS (i FOR ORDINALITY)) AS search_keys WHERE t.id = 1"
    ))->mapWithKeys(fn ($row) => [(string) $row->name => ['length' => (int) $row->length, 'value' => $row->value]])->all());

    // The pre-DB-7 JSON PATH column form, recorded for comparison only.
    $jsonPathColumn = ProbeReport::attempt(fn () => array_map(fn ($row) => (string) $row->name, $db->select(
        "SELECT JSON_UNQUOTE(g.k) AS name FROM probe_prb16 t, JSON_TABLE(COALESCE(JSON_KEYS(t.data), '[]'), '\$[*]' COLUMNS (k JSON PATH '\$')) g WHERE t.id = 1"
    )));
    $storedText = (string) $db->scalar('SELECT CAST(data AS CHAR) FROM probe_prb16 WHERE id = 1');

    $varchar = ProbeReport::attempt(fn () => array_map('intval', array_column($db->select(
        "SELECT CHAR_LENGTH(g.k) AS length FROM probe_prb16 t, JSON_TABLE(JSON_KEYS(t.data), '$[*]' COLUMNS (k VARCHAR(255) PATH '$')) g WHERE t.id = 1"
    ), 'length')));

    ProbeReport::observe('PRB-16', $engine, 'json_keys_non_objects', $nonObjects);
    ProbeReport::observe('PRB-16', $engine, 'enumerated', $enumerated);
    ProbeReport::observe('PRB-16', $engine, 'varchar255_lengths', $varchar);
    ProbeReport::observe('PRB-16', $engine, 'json_path_column_names', $jsonPathColumn);
    ProbeReport::observe('PRB-16', $engine, 'mirrors', 'MySqlFamilySearchSql::fieldsMatch() key walk at '.ProbeSql::SOURCE);

    $expected = collect($data)->mapWithKeys(fn ($value, $key) => [(string) $key => ['length' => mb_strlen((string) $key), 'value' => $value]])->all();
    ksort($expected, SORT_STRING);
    $got = $enumerated['ok'] ?? $enumerated;
    is_array($got) && ksort($got, SORT_STRING);

    expect(preg_match($escape, $inserted))->toBe(1, 'the inserted keys must carry JSON escapes');

    if (ProbeTargets::isMariaDb($engine)) {
        expect(preg_match($escape, $storedText))->toBe(1, 'MariaDB keeps the escaped keys verbatim');
    }

    // array_key_exists, not ??: a stored null result is the value under test (run 173).
    expect(array_map(fn ($r) => array_key_exists('ok', $r) ? $r['ok'] : $r, $nonObjects))->toBe([
        'array' => null, 'number' => null, 'string' => null, 'null' => null, 'boolean' => null, 'empty_object' => '[]',
    ])->and($got)->toBe($expected);
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-16');
