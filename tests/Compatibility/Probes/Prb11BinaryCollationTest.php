<?php

use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeSql;
use Tests\Compatibility\ProbeTargets;
use Tests\TestCase;

/**
 * PRB-11 -- binary NO PAD collations and the collation of JSON results (contract 4.1, 4.3, 4.9; DB-3, DB-4, DB-6).
 *
 * Identity columns (4.9) need byte equality with significant trailing spaces; the D4
 * record sort and compare need byte order; the role grant needs byte equality on a JSON
 * string. This pins, per engine:
 *  - the binary NO PAD collation exists and behaves as one on a column;
 *  - what collation JSON_UNQUOTE results carry (MySQL: utf8mb4_bin, PAD SPACE -- why
 *    DB-4b's `stringEquals` compares binary casts; the old length-guarded form is
 *    recorded, not asserted, since no code uses it any more);
 *  - `COLLATE <bin>` applies to a CASE over JSON_UNQUOTE and gives byte order;
 *  - `CAST(x AS BINARY)` equality is NO PAD.
 */
uses(TestCase::class)->group('probes');

afterEach(fn () => ProbeTargets::cleanup());
afterAll(fn () => ProbeReport::write());

it('PRB-11 the binary NO PAD collation behaves as the dialect assumes', function (string $engine): void {
    $db = ProbeTargets::connect($engine);
    $bin = ProbeTargets::binCollation($engine);

    ProbeTargets::table($db, $engine, 'probe_prb11', "id INT PRIMARY KEY, s VARCHAR(64) COLLATE {$bin} NOT NULL, doc JSON NOT NULL");

    $strings = [1 => 'a', 2 => 'B', 3 => 'b', 4 => 'A', 5 => 'a ', 6 => 'é', 7 => 'Z', 8 => '_'];
    foreach ($strings as $id => $s) {
        $db->insert('INSERT INTO probe_prb11 (id, s, doc) VALUES (?, ?, ?)', [$id, $s, json_encode(['k' => $s])]);
    }

    $one = fn (string $sql, array $bindings = []) => ProbeReport::attempt(fn () => $db->scalar($sql, $bindings));
    $key = "(CASE JSON_TYPE(JSON_EXTRACT(doc, '$.\"k\"')) WHEN 'STRING' THEN JSON_UNQUOTE(JSON_EXTRACT(doc, '$.\"k\"')) END) COLLATE {$bin}";
    $e = "JSON_UNQUOTE(JSON_EXTRACT(doc, '$.\"k\"'))";

    $observed = [
        'collation_exists' => $one('SELECT COUNT(*) FROM information_schema.COLLATIONS WHERE COLLATION_NAME = ?', [$bin]),
        'show_collation' => ProbeReport::attempt(fn () => array_map(fn ($r) => (array) $r, $db->select("SHOW COLLATION LIKE '{$bin}'"))),
        // The fixture holds 'a' (1), 'A' (4) and 'a ' (5): each equality must find only its own row.
        'column_trailing_space_equal' => ProbeReport::attempt(fn () => array_map('intval', array_column($db->select("SELECT id FROM probe_prb11 WHERE s = 'a ' ORDER BY id"), 'id'))),
        'column_a_equal' => ProbeReport::attempt(fn () => array_map('intval', array_column($db->select("SELECT id FROM probe_prb11 WHERE s = 'a' ORDER BY id"), 'id'))),
        'column_case_equal' => ProbeReport::attempt(fn () => array_map('intval', array_column($db->select("SELECT id FROM probe_prb11 WHERE s = 'A' ORDER BY id"), 'id'))),
        'column_shorter_sorts_first' => $one("SELECT CASE WHEN CAST('a' AS CHAR) COLLATE {$bin} < CAST('a ' AS CHAR) COLLATE {$bin} THEN 1 ELSE 0 END"),
        'json_unquote_collation' => $one("SELECT COLLATION({$e}) FROM probe_prb11 WHERE id = 1"),
        'json_column_collation' => $one('SELECT COLLATION(doc) FROM probe_prb11 WHERE id = 1'),
        'json_unquote_pad_space_equal' => $one("SELECT COUNT(*) FROM probe_prb11 WHERE id = 1 AND {$e} = 'a '"),
        'json_unquote_guarded_equal' => $one("SELECT COUNT(*) FROM probe_prb11 WHERE id = 1 AND ({$e} IS NOT NULL AND {$e} = ? AND CHAR_LENGTH({$e}) = CHAR_LENGTH(?))", ['a ', 'a ']),
        'json_unquote_guarded_self' => $one("SELECT COUNT(*) FROM probe_prb11 WHERE id = 5 AND ({$e} IS NOT NULL AND {$e} = ? AND CHAR_LENGTH({$e}) = CHAR_LENGTH(?))", ['a ', 'a ']),
        'case_key_collation' => $one("SELECT COLLATION({$key}) FROM probe_prb11 WHERE id = 1"),
        'case_key_order' => ProbeReport::attempt(fn () => array_column($db->select("SELECT s FROM probe_prb11 ORDER BY {$key}, id"), 's')),
        'case_key_range' => ProbeReport::attempt(fn () => array_column($db->select("SELECT s FROM probe_prb11 WHERE {$key} > CAST(? AS CHAR) COLLATE {$bin} ORDER BY {$key}, id", ['a']), 's')),
        'binary_trailing_space_equal' => $one("SELECT CAST('a' AS BINARY) = CAST('a ' AS BINARY)"),
        'binary_case_equal' => $one("SELECT CAST('A' AS BINARY) = CAST('a' AS BINARY)"),
        'binary_role_grant' => $one("SELECT COUNT(*) FROM probe_prb11 WHERE CAST({$e} AS BINARY) = CAST(? AS BINARY)", ['a']),
    ];

    foreach ($observed as $name => $value) {
        ProbeReport::observe('PRB-11', $engine, $name, $value);
    }

    $byteOrder = array_values($strings);
    sort($byteOrder, SORT_STRING);

    expect((int) ($observed['collation_exists']['ok'] ?? 0))->toBe(1)
        ->and($observed['column_trailing_space_equal'])->toBe(['ok' => [5]])
        ->and($observed['column_a_equal'])->toBe(['ok' => [1]])
        ->and($observed['column_case_equal'])->toBe(['ok' => [4]])
        ->and((int) $observed['column_shorter_sorts_first']['ok'])->toBe(1)
        ->and($observed['case_key_collation'])->toBe(['ok' => $bin])
        ->and($observed['case_key_order'])->toBe(['ok' => $byteOrder])
        ->and($observed['case_key_range'])->toBe(['ok' => array_values(array_filter($byteOrder, fn ($s) => strcmp($s, 'a') > 0))])
        ->and((int) $observed['binary_trailing_space_equal']['ok'])->toBe(0)
        ->and((int) $observed['binary_case_equal']['ok'])->toBe(0)
        ->and((int) $observed['binary_role_grant']['ok'])->toBe(1);

    if (ProbeTargets::isMySql($engine)) {
        expect($observed['json_unquote_collation'])->toBe(['ok' => 'utf8mb4_bin']);
    }
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-11');

/*
 * DB-4/DB-4b do not use the collations above for record strings. This case mirrors
 * MySqlFamilyJsonSql::stringComparisonValue(), ::textSortKey(), ::textSortOperand() and
 * ::stringEquals() (DB-4b: binary, one binding), copied in ProbeSql at 280cacc. The
 * collation probes above stay, because DB-3 still sets those connection defaults.
 *
 * The byte cases are written as Core writes them (json_encode, default flags: \u escapes,
 * surrogate pairs for astral characters) and, separately, as raw UTF-8; the probe checks
 * the escape bytes are really in the inserted text (QA2-CI-4).
 */
it('PRB-11 CAST(... AS BINARY) compares and sorts in UTF-8 byte order (DB-4 forms)', function (string $engine): void {
    $db = ProbeTargets::connect($engine);
    ProbeTargets::table($db, $engine, 'probe_prb11b', 'id INT PRIMARY KEY, data JSON NOT NULL');

    $fixture = ProbeTargets::BYTE_ORDER_FIXTURE;
    $n = count($fixture);
    foreach ($fixture as $i => $s) {
        // json_encode's default flags, as Core writes: MariaDB keeps the \u escapes verbatim.
        $db->insert('INSERT INTO probe_prb11b (id, data) VALUES (?, ?)', [$i + 1, json_encode(['s' => $s])]);
    }

    // label => [stored text, expected HEX of the unquoted bytes, must carry a \u escape]
    $core = fn (string $s) => json_encode(['s' => $s]);
    $raw = fn (string $s) => json_encode(['s' => $s], JSON_UNESCAPED_UNICODE);
    $bytes = [
        'escaped_e_acute' => [$core('é'), 'C3A9', true],
        'raw_e_acute' => [$raw('é'), 'C3A9', false],
        'escaped_cjk' => [$core('日'), 'E697A5', true],
        'raw_cjk' => [$raw('日'), 'E697A5', false],
        'escaped_surrogate_pair' => [$core('😀'), 'F09F9880', true],
        'raw_emoji' => [$raw('😀'), 'F09F9880', false],
        'escaped_quote' => [$core('a"b'), '612262', false],
        'escaped_slash' => [$core('a/b'), '612F62', false],
        'trailing_space' => [$core('a '), '6120', false],
    ];
    $escape = '/'.preg_quote(chr(92), '/').'u[0-9a-fA-F]{4}/';
    $notEscaped = array_keys(array_filter($bytes, fn ($case) => $case[2] && preg_match($escape, $case[0]) !== 1));
    $id = 100;
    foreach ($bytes as $label => [$doc]) {
        $db->insert('INSERT INTO probe_prb11b (id, data) VALUES (?, ?)', [++$id, $doc]);
    }

    $comparison = ProbeSql::stringComparisonValue('s');
    $sortKey = ProbeSql::textSortKey('s');
    $sortOperand = ProbeSql::textSortOperand();

    $strings = fn (string $where, string $order, array $bindings = []) => ProbeReport::attempt(fn () => array_map(
        fn ($row) => $fixture[(int) $row->id - 1],
        $db->select("SELECT id FROM probe_prb11b WHERE id <= {$n} AND {$where} ORDER BY {$order}, id", $bindings)
    ));

    $unquoted = [];
    $id = 100;
    foreach (array_keys($bytes) as $label) {
        $unquoted[$label] = $db->scalar("SELECT HEX({$comparison}) FROM probe_prb11b WHERE id = ?", [++$id]);
    }

    $observed = [
        'order_by_sort_key' => $strings('1 = 1', $sortKey),
        'order_by_comparison_value' => $strings('1 = 1', $comparison),
        'greater_than_bind_a' => $strings("{$comparison} > ?", $comparison, ['a']),
        'less_than_bind_e_acute' => $strings("{$comparison} < ?", $comparison, ['é']),
        'equal_bind_a' => $strings("{$comparison} = ?", $comparison, ['a']),
        'equal_bind_a_space' => $strings("{$comparison} = ?", $comparison, ['a ']),
        'equal_bind_upper_a' => $strings("{$comparison} = ?", $comparison, ['A']),
        'sort_key_vs_operand_greater' => $strings("{$sortKey} > {$sortOperand}", $sortKey, ['a']),
        'literal_trailing_space_equal' => ProbeReport::attempt(fn () => (int) $db->scalar("SELECT CAST('a' AS BINARY) = CAST('a ' AS BINARY)")),
        'literal_a_before_a_space' => ProbeReport::attempt(fn () => (int) $db->scalar("SELECT CAST('a' AS BINARY) < CAST('a ' AS BINARY)")),
        'unquoted_bytes' => $unquoted,
        'core_cases_without_escape' => $notEscaped,
    ];

    // DB-4b stringEquals(stringValue('s'), ?): byte-equal, NO PAD, one binding.
    foreach (['a', 'A', 'a '] as $value) {
        $equals = ProbeSql::stringEquals(ProbeSql::stringValue('s'), $value);
        $observed['string_equals_'.bin2hex($value)] = $strings($equals->sql, 'id', $equals->bindings);
    }

    foreach ($observed as $name => $value) {
        ProbeReport::observe('PRB-11', $engine, "binary_{$name}", $value);
    }

    $byteOrder = $fixture;
    sort($byteOrder, SORT_STRING);
    $after = fn (string $bound) => array_values(array_filter($byteOrder, fn ($s) => strcmp($s, $bound) > 0));
    $before = fn (string $bound) => array_values(array_filter($byteOrder, fn ($s) => strcmp($s, $bound) < 0));

    expect($observed['order_by_sort_key'])->toBe(['ok' => $byteOrder])
        ->and($observed['order_by_comparison_value'])->toBe(['ok' => $byteOrder])
        ->and($observed['greater_than_bind_a'])->toBe(['ok' => $after('a')])
        ->and($observed['less_than_bind_e_acute'])->toBe(['ok' => $before('é')])
        ->and($observed['equal_bind_a'])->toBe(['ok' => ['a']])
        ->and($observed['equal_bind_a_space'])->toBe(['ok' => ['a ']])
        ->and($observed['equal_bind_upper_a'])->toBe(['ok' => ['A']])
        ->and($observed['sort_key_vs_operand_greater'])->toBe(['ok' => $after('a')])
        ->and($observed['literal_trailing_space_equal'])->toBe(['ok' => 0])
        ->and($observed['literal_a_before_a_space'])->toBe(['ok' => 1])
        ->and($observed['string_equals_61'])->toBe(['ok' => ['a']])
        ->and($observed['string_equals_41'])->toBe(['ok' => ['A']])
        ->and($observed['string_equals_6120'])->toBe(['ok' => ['a ']])
        ->and($notEscaped)->toBe([], 'the Core-written byte cases must carry \\u escapes')
        ->and($unquoted)->toBe(array_map(fn ($case) => $case[1], $bytes));
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-11');

/*
 * Follow-up F-DB4-1, closed by DB-4b: MySqlFamilyJsonSql::stringEquals() now compares
 * binary casts (ProbeSql copy at 280cacc), so equality no longer depends on the collation
 * of the JSON_UNQUOTE result -- which on MariaDB is the connection collation. Asserted on a
 * connection without a configured collation (server default) as well as the contract one;
 * the collation-dependent plain `=` is recorded next to it.
 */
it('PRB-11 DB-4b stringEquals is byte-exact whatever the connection collation (F-DB4-1)', function (string $engine): void {
    $contract = ProbeTargets::connect($engine);
    $serverDefault = ProbeTargets::connect($engine, 'srvcoll', ['collation' => null]);
    ProbeTargets::table($contract, $engine, 'probe_prb11c', 'id INT PRIMARY KEY, data JSON NOT NULL');
    $contract->insert('INSERT INTO probe_prb11c (id, data) VALUES (1, ?)', ['{"s": "a"}']);

    $e = ProbeSql::stringValue('s');

    // Every read is attempted: the plain `=` and COLLATION() rows are evidence, and an engine
    // may refuse them (run 173: 1267 on both families); only stringEquals is asserted.
    $read = function ($db) use ($e): array {
        $count = function (string $value) use ($db, $e): array {
            $equals = ProbeSql::stringEquals($e, $value);

            return ProbeReport::attempt(fn () => (int) $db->scalar("SELECT COUNT(*) FROM probe_prb11c WHERE {$equals->sql}", $equals->bindings));
        };

        return [
            'collation_connection' => ProbeReport::attempt(fn () => $db->scalar('SELECT @@SESSION.collation_connection')),
            'json_unquote_collation' => ProbeReport::attempt(fn () => $db->scalar("SELECT COLLATION({$e}) FROM probe_prb11c WHERE id = 1")),
            'plain_equals_upper_a' => ProbeReport::attempt(fn () => (int) $db->scalar("SELECT COUNT(*) FROM probe_prb11c WHERE {$e} = ?", ['A'])),
            'plain_equals_a_space' => ProbeReport::attempt(fn () => (int) $db->scalar("SELECT COUNT(*) FROM probe_prb11c WHERE {$e} = ?", ['a '])),
            'string_equals_a' => $count('a'),
            'string_equals_upper_a' => $count('A'),
            'string_equals_a_space' => $count('a '),
        ];
    };

    $observed = ['contract' => $read($contract), 'server_default' => $read($serverDefault)];

    ProbeReport::observe('PRB-11', $engine, 'f_db4_1_string_equals', $observed);

    foreach ($observed as $connection => $row) {
        expect([$row['string_equals_a'], $row['string_equals_upper_a'], $row['string_equals_a_space']])
            ->toBe([['ok' => 1], ['ok' => 0], ['ok' => 0]], "{$connection}: stringEquals must run and be byte-exact");
    }
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-11');
