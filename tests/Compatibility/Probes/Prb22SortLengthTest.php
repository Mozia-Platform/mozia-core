<?php

use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeTargets;
use Tests\TestCase;

/**
 * PRB-22 -- the 1024-byte sort key cut (contract 4.1 as amended, Q7; DB-4).
 *
 * An ORDER BY on the MySQL family compares only the first `max_sort_length` bytes of a
 * string, while `=` and `>` compare the whole string. DB-4 makes the two agree by cutting
 * both sides to the same 1024 bytes: the key is `LEFT(CAST(<string or boolean> AS BINARY),
 * 1024)` and the cursor operand `LEFT(CAST(? AS BINARY), 1024)`. Strings equal in their
 * first 1024 bytes are then equal everywhere, and the id decides. This pins:
 *  - LEFT on a binary string cuts at exactly 1024 bytes, even inside a character;
 *  - ORDER BY, `=` and `>` agree for two strings that differ only after byte 1024, and a
 *    cursor walk in the DB-4 form visits every row once;
 *  - `max_sort_length` is at least 1024 (recorded and asserted).
 */
uses(TestCase::class)->group('probes');

afterEach(fn () => ProbeTargets::cleanup());
afterAll(fn () => ProbeReport::write());

it('PRB-22 the 1024-byte binary key and its cursor operand agree with ORDER BY', function (string $engine): void {
    $db = ProbeTargets::connect($engine);
    ProbeTargets::table($db, $engine, 'probe_prb22', 'id INT PRIMARY KEY, data JSON NOT NULL');

    $prefix = str_repeat('x', 1024);
    $keys = [
        1 => $prefix.'b',
        2 => $prefix.'a',
        3 => 'y',
        4 => 'a',
        5 => str_repeat('x', 1023).'é', // é is two bytes: the cut falls between them
    ];
    foreach ($keys as $id => $key) {
        $db->insert('INSERT INTO probe_prb22 (id, data) VALUES (?, ?)', [$id, json_encode(['s' => $key])]);
    }

    $json = "json_extract(data, '$.\"s\"')";
    $key = "LEFT(CAST((CASE JSON_TYPE({$json}) WHEN 'STRING' THEN JSON_UNQUOTE({$json}) WHEN 'BOOLEAN' THEN JSON_UNQUOTE({$json}) END) AS BINARY), 1024)";
    $operand = 'LEFT(CAST(? AS BINARY), 1024)';
    $ids = fn (string $sql, array $bindings = []) => array_map('intval', array_column($db->select($sql, $bindings), 'id'));

    $cut = (array) $db->selectOne("SELECT LENGTH({$key}) AS length, HEX(RIGHT({$key}, 2)) AS tail FROM probe_prb22 WHERE id = 5");
    $operandCut = (array) $db->selectOne("SELECT LENGTH({$operand}) AS length, HEX(RIGHT({$operand}, 1)) AS tail", [$keys[5], $keys[5]]);

    $walk = [];
    $last = null;
    for ($guard = 0; $guard < 10; $guard++) {
        $row = $last === null
            ? $db->selectOne("SELECT id, data FROM probe_prb22 ORDER BY {$key}, id LIMIT 1")
            : $db->selectOne(
                "SELECT id, data FROM probe_prb22 WHERE ({$key} > {$operand} OR ({$key} = {$operand} AND id > ?)) ORDER BY {$key}, id LIMIT 1",
                [$last['s'], $last['s'], $last['id']]
            );

        if ($row === null) {
            break;
        }

        $walk[] = (int) $row->id;
        // The cursor carries the full stored value, as RecordQueryBuilder does; the operand cuts it.
        $last = ['id' => (int) $row->id, 's' => json_decode((string) $row->data, true)['s']];
    }

    $observed = [
        'max_sort_length' => (int) $db->scalar('SELECT @@SESSION.max_sort_length'),
        'key_cut_of_mid_character' => ['length' => (int) $cut['length'], 'last_two_bytes_hex' => $cut['tail']],
        'operand_cut_of_mid_character' => ['length' => (int) $operandCut['length'], 'last_byte_hex' => $operandCut['tail']],
        'order_by' => $ids("SELECT id FROM probe_prb22 ORDER BY {$key}, id"),
        'equal_to_prefix_a' => $ids("SELECT id FROM probe_prb22 WHERE {$key} = {$operand} ORDER BY id", [$keys[2]]),
        'greater_than_prefix_a' => $ids("SELECT id FROM probe_prb22 WHERE {$key} > {$operand} ORDER BY {$key}, id", [$keys[2]]),
        'cursor_walk' => $walk,
    ];

    ProbeReport::observe('PRB-22', $engine, 'binary_key_cut', $observed);

    // Byte order of the cut keys: 'a' (4); the two keys cut to 'x'*1024 (1, 2) tie and go by
    // id; 'x'*1023 followed by the lone byte 0xC3 (5) sorts after them; then 'y' (3).
    expect($observed['max_sort_length'])->toBeGreaterThanOrEqual(1024)
        ->and($observed['key_cut_of_mid_character'])->toBe(['length' => 1024, 'last_two_bytes_hex' => '78C3'])
        ->and($observed['operand_cut_of_mid_character'])->toBe(['length' => 1024, 'last_byte_hex' => 'C3'])
        ->and($observed['order_by'])->toBe([4, 1, 2, 5, 3])
        ->and($observed['equal_to_prefix_a'])->toBe([1, 2])
        ->and($observed['greater_than_prefix_a'])->toBe([5, 3])
        ->and($observed['cursor_walk'])->toBe($observed['order_by']);
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-22');
