<?php

use App\Support\Database\Dialect\HiddenFieldSubject;
use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeSql;
use Tests\Compatibility\ProbeTargets;
use Tests\TestCase;

/**
 * PRB-14 -- search option M1 on the MySQL family, as DB-7 runs it (contract 4.4, D1; ruling Q1).
 *
 * Mirrors MySqlFamilySearchSql::visibleTermMatch() for a caller from whom nothing is hidden
 * (fieldsMatch(data, null) with PostgresSearchSql::likePattern(), both bindings), copied in
 * ProbeSql at 280cacc. A record matches when a top-level key name, or a string scalar at
 * any depth under a top-level key, contains the term case-insensitively and
 * accent-sensitively under utf8mb4_0900_as_ci (MySQL) / utf8mb4_uca1400_as_ci (MariaDB).
 *
 * Storage is written exactly as Core writes it: json_encode with default flags, so every
 * non-ASCII character is a \uXXXX escape, which MariaDB keeps verbatim. The probe checks
 * those bytes in the text it inserts and, on MariaDB, in the text the server stores, so
 * the escaped-storage path is really exercised (QA2-CI-1). Raw UTF-8 storage (another
 * client, or a future JSON_UNESCAPED_UNICODE write) is covered by separate cases.
 *
 * Ruling Q1: if this fails on an engine together with PRB-15, M3 is escalated. Canonical
 * equivalence, width and default-ignorables are engine-dependent on the MySQL family
 * (contract 4.4 items 2, 3, 7): a separate test records them without asserting the match.
 */
uses(TestCase::class)->group('probes');

afterEach(fn () => ProbeTargets::cleanup());
afterAll(fn () => ProbeReport::write());

/** The JSON text of $doc as Core writes it ('core': \u escapes) or unescaped ('raw'). */
function prb14Json(array $doc, string $storage): string
{
    return $storage === 'core' ? json_encode($doc) : json_encode($doc, JSON_UNESCAPED_UNICODE);
}

/** Whether $text carries a JSON \u escape (the backslash built with chr(), not typed). */
function prb14HasEscape(string $text): bool
{
    return preg_match('/'.preg_quote(chr(92), '/').'u[0-9a-fA-F]{4}/', $text) === 1;
}

/**
 * @param  array<string, array{0: array, 1: string, 2: bool, 3: string}>  $cases  label => [data, term, expected, storage]
 * @return array<string, array<string, mixed>>
 */
function prb14Run(string $engine, array $cases): array
{
    $db = ProbeTargets::connect($engine);
    ProbeTargets::table($db, $engine, 'probe_prb14', 'id INT PRIMARY KEY, data JSON');
    $family = ProbeTargets::isMySql($engine) ? 'mysql' : 'mariadb';

    $observed = [];
    $id = 0;

    foreach ($cases as $label => [$data, $term, $expected, $storage]) {
        $id++;
        $text = prb14Json($data, $storage);
        $db->insert('INSERT INTO probe_prb14 (id, data) VALUES (?, ?)', [$id, $text]);
        $stored = (string) $db->scalar('SELECT CAST(data AS CHAR) FROM probe_prb14 WHERE id = ?', [$id]);

        $match = ProbeSql::visibleTermMatchOpen('data', $term, $family);
        $result = ProbeReport::attempt(fn () => (bool) $db->scalar(
            "SELECT {$match->sql} FROM probe_prb14 WHERE id = ?",
            [...$match->bindings, $id]
        ));

        $observed[$label] = [
            'storage' => $storage,
            'inserted' => $text,
            'inserted_has_escape' => prb14HasEscape($text),
            'stored_has_escape' => prb14HasEscape($stored),
            'expected' => $expected,
            'matched' => $result['ok'] ?? $result,
        ];
    }

    return $observed;
}

/**
 * Every case whose text has non-ASCII characters and is written as Core writes it must
 * really carry \u escapes when inserted, and MariaDB must keep them.
 *
 * @return list<string> the cases that do not
 */
function prb14EscapeDefects(string $engine, array $observed, array $cases): array
{
    $defects = [];

    foreach ($observed as $label => $row) {
        $nonAscii = preg_match('/[^\x00-\x7F]/', json_encode($cases[$label][0], JSON_UNESCAPED_UNICODE)) === 1;

        if ($row['storage'] !== 'core' || ! $nonAscii) {
            continue;
        }

        if (! $row['inserted_has_escape'] || (ProbeTargets::isMariaDb($engine) && ! $row['stored_has_escape'])) {
            $defects[] = $label;
        }
    }

    return $defects;
}

it('PRB-14 M1 matches string scalars case-insensitively and accent-sensitively, on Core-written storage', function (string $engine): void {
    $cases = [];
    foreach (['core', 'raw'] as $storage) {
        $cases += [
            "case_folding_latin1_{$storage}" => [['f' => 'Élan vital'], 'élan', true, $storage],
            "case_folding_ascii_{$storage}" => [['f' => 'Hello World'], 'hELLO w', true, $storage],
            "accent_sensitive_{$storage}" => [['f' => 'Élan'], 'elan', false, $storage],
            "lower_term_upper_store_{$storage}" => [['f' => 'été'], 'ÉTÉ', true, $storage],
            "upper_store_lower_term_{$storage}" => [['f' => 'ÉTÉ'], 'été', true, $storage],
            "greek_{$storage}" => [['f' => 'ΑΒΓ δέλτα'], 'αβγ ΔΈΛΤΑ', true, $storage],
            "cyrillic_{$storage}" => [['f' => 'ПРИВЕТ мир'], 'привет МИР', true, $storage],
            "latin_ext_a_{$storage}" => [['f' => 'ŁÓDŹ'], 'łódź', true, $storage],
            "emoji_{$storage}" => [['f' => 'hi 😀 there'], '😀', true, $storage],
            "cjk_{$storage}" => [['f' => '日本語'], '本', true, $storage],
            "nested_non_ascii_{$storage}" => [['f' => ['deep' => ['x', ['z' => 'Ça va']]]], 'ça', true, $storage],
        ];
    }

    $cases += [
        'nested_array_string' => [['f' => ['deep' => ['x', ['deeper' => 'Needle here']]]], 'needle', true, 'core'],
        'top_level_string' => [['f' => 'plain'], 'lai', true, 'core'],
        'number_not_searched' => [['f' => ['n' => 12345]], '234', false, 'core'],
        'number_top_level' => [['f' => 12345], '234', false, 'core'],
        'boolean_not_searched' => [['f' => ['b' => true]], 'true', false, 'core'],
        'null_not_searched' => [['f' => ['z' => null]], 'null', false, 'core'],
        'nested_key_not_searched' => [['f' => ['secretkey' => 'v']], 'secret', false, 'core'],
        'escaped_percent' => [['f' => '50% off'], '50%', true, 'core'],
        'escaped_percent_literal' => [['f' => '500 off'], '50%', false, 'core'],
        'escaped_underscore' => [['f' => 'a_b'], 'a_b', true, 'core'],
        'escaped_underscore_literal' => [['f' => 'axb'], 'a_b', false, 'core'],
        'escaped_bang' => [['f' => 'wow!'], 'w!', true, 'core'],
        'escaped_bang_literal' => [['f' => 'wow'], 'w!', false, 'core'],
        'quote_in_term' => [['f' => 'say "hi"'], '"hi"', true, 'core'],
        'backslash_in_term' => [['f' => 'a\\b'], 'a\\b', true, 'core'],
        'slash_escaped_by_core' => [['f' => 'a/b'], 'a/b', true, 'core'],
        'no_match' => [['f' => 'abc'], 'abd', false, 'core'],
    ];

    $observed = prb14Run($engine, $cases);
    $escapeDefects = prb14EscapeDefects($engine, $observed, $cases);

    ProbeReport::observe('PRB-14', $engine, 'm1', $observed);
    ProbeReport::observe('PRB-14', $engine, 'mirrors', 'MySqlFamilySearchSql::visibleTermMatch() (subject null) at '.ProbeSql::SOURCE);

    expect($escapeDefects)->toBe([], 'Core-written cases must carry JSON escapes (and MariaDB must keep them)')
        ->and(array_filter($observed, fn ($row) => $row['matched'] !== $row['expected']))->toBe([]);
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-14');

it('PRB-14 M1 matches top-level key names (LIKE under the as_ci collation), escaped keys included', function (string $engine): void {
    $keys = ['Élan' => 1, 'ПРИВЕТ' => 2, 'a_b' => 3, '50%' => 4, 'emoji😀key' => 5, 'wow!' => 6, 'plain' => 7];
    $nested = ['outer' => ['NestedKey' => 1]];

    $cases = [];
    foreach (['core', 'raw'] as $storage) {
        $cases += [
            "key_case_folding_{$storage}" => [$keys, 'élan', true, $storage],
            "key_accent_sensitive_{$storage}" => [$keys, 'elan', false, $storage],
            "key_substring_{$storage}" => [$keys, 'LAN', true, $storage],
            "key_cyrillic_{$storage}" => [$keys, 'привет', true, $storage],
            "key_emoji_{$storage}" => [$keys, '😀', true, $storage],
            "key_underscore_literal_{$storage}" => [$keys, 'a_b', true, $storage],
            "key_underscore_not_wildcard_{$storage}" => [['axb' => 1], 'a_b', false, $storage],
            "key_percent_literal_{$storage}" => [$keys, '50%', true, $storage],
            "key_percent_not_wildcard_{$storage}" => [['500' => 1], '50%', false, $storage],
            "key_bang_{$storage}" => [$keys, 'w!', true, $storage],
            "nested_key_not_matched_{$storage}" => [$nested, 'nestedkey', false, $storage],
            "number_value_not_matched_{$storage}" => [$keys, '7', false, $storage],
        ];
    }

    $observed = prb14Run($engine, $cases);
    $escapeDefects = prb14EscapeDefects($engine, $observed, $cases);

    ProbeReport::observe('PRB-14', $engine, 'key_names', $observed);

    expect($escapeDefects)->toBe([], 'Core-written cases must carry JSON escapes (and MariaDB must keep them)')
        ->and(array_filter($observed, fn ($row) => $row['matched'] !== $row['expected']))->toBe([]);
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-14');

/*
 * Contract 4.4 items 2, 3 and 7 make no-normalisation, width-sensitivity and literal
 * default-ignorables PostgreSQL guarantees; on the MySQL family they are engine-dependent,
 * like the item-5 exclusions (QA2-CI-8). Every case here is therefore recorded, not asserted
 * for its match result: the observed result goes to the report. What is asserted is what the
 * contract asks of engine-dependent cases on every engine -- the query runs without error --
 * and that the storage is Core-written (escaped).
 */
it('PRB-14 M1 on the engine-dependent D1 cases: recorded, runs without error', function (string $engine): void {
    $combining = mb_chr(0x0301, 'UTF-8');
    $softHyphen = mb_chr(0x00AD, 'UTF-8');
    $zwj = mb_chr(0x200D, 'UTF-8');

    // The "expected" column is the PostgreSQL behaviour, kept for comparison in the report.
    $cases = [
        // Contract 4.4 item 2: no normalisation (pg only).
        'precomposed_vs_decomposed' => [['f' => 'café'], 'cafe'.$combining, false, 'core'],
        'decomposed_vs_precomposed' => [['f' => 'cafe'.$combining], 'café', false, 'core'],
        // Item 3: width-sensitive (pg only).
        'fullwidth_vs_ascii' => [['f' => 'ＡＢＣ'], 'abc', false, 'core'],
        // Item 7: default-ignorable code points are literal (pg only).
        'soft_hyphen' => [['f' => 'ab'.$softHyphen.'cd'], 'abcd', false, 'core'],
        'zero_width_joiner' => [['f' => 'ab'.$zwj.'cd'], 'abcd', false, 'core'],
        // Item 5 exclusions: engine-dependent by definition.
        'sharp_s_vs_ss' => [['f' => 'straße'], 'strasse', false, 'core'],
        'dotless_i' => [['f' => 'ılık'], 'ilik', false, 'core'],
    ];

    $observed = prb14Run($engine, $cases);

    ProbeReport::observe('PRB-14', $engine, 'd1_engine_dependent', $observed);

    expect(prb14EscapeDefects($engine, $observed, $cases))->toBe([])
        ->and(array_keys(array_filter($observed, fn ($row) => ! is_bool($row['matched']))))->toBe([], 'these queries must run without error');
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-14');

/*
 * QA2-CI-9: DB-7's redaction. Mirrors MySqlFamilySearchSql::visibleTermMatch() with a
 * subject -- hiddenEntries(), poisoned(), carriesHiddenFields(), fieldsMatch(data, names)
 * -- copied in ProbeSql at 341cf52. Record data and ACL are written as Core writes them
 * (json_encode: non-ASCII keys, values and role slugs as escapes, kept verbatim by MariaDB).
 *
 * Each term lives under known top-level keys; each row hides a known set of keys from its
 * subject (or is poisoned: an entry that can name no field). A row matches a term exactly
 * when the row is not poisoned and one of the term's keys is visible. In particular a term
 * found only under hidden keys never matches: hidden fields contribute nothing.
 */
it('PRB-14 DB-7 redaction: hidden fields never contribute a match, on Core-written storage', function (string $engine): void {
    $db = ProbeTargets::connect($engine);
    ProbeTargets::table($db, $engine, 'probe_prb14h', 'id INT PRIMARY KEY, data JSON NOT NULL, acl JSON NULL');
    $family = ProbeTargets::isMySql($engine) ? 'mysql' : 'mariadb';

    $data = ['Élan' => 'secret-é-term', 'visible' => 'open text', 'nested' => ['inner' => 'deep-ü-term'], 'ключ' => 'ключ-value'];

    // term => the top-level keys it is found under (name or string at any depth)
    $locations = [
        'secret-é' => ['Élan'],
        'élan' => ['Élan'],
        'deep-ü' => ['nested'],
        'ключ' => ['ключ'],
        'open text' => ['visible'],
        'visib' => ['visible'],
    ];

    $map = fn (array $hiddenFields) => ['field_access' => ['hidden_fields' => $hiddenFields]];
    $numericRoleList = array_fill(0, 12, null);
    $numericRoleList[12] = ['visible'];

    // id => [subject, ACL (PHP value as Core stores it, null for SQL NULL), hidden keys, poisoned]
    $rows = [
        1 => [HiddenFieldSubject::appUser(5), $map(['app_users' => ['5' => ['Élan', 'nested']]]), ['Élan', 'nested'], false],
        2 => [HiddenFieldSubject::appUser(5), $map(['app_users' => [null, null, null, null, null, ['ключ']]]), ['ключ'], false],
        3 => [HiddenFieldSubject::appUser(5), $map(['users' => ['5' => ['nested.inner']]]), ['nested'], false],
        4 => [HiddenFieldSubject::appUser(5), $map(['app_users' => ['5' => [1.5]]]), [], true],
        5 => [HiddenFieldSubject::appUser(5), $map(['app_users' => ['6' => ['Élan']]]), [], false],
        6 => [HiddenFieldSubject::dashboardUser(7, 'editor'), $map(['roles' => ['editor' => ['Élan']], 'dashboard_users' => ['7' => ['ключ']]]), ['Élan', 'ключ'], false],
        7 => [HiddenFieldSubject::dashboardUser(7, '12'), $map(['roles' => $numericRoleList]), ['visible'], false],
        8 => [HiddenFieldSubject::dashboardUser(7, 'é-role'), $map(['roles' => ['é-role' => ['visible', 'nested']]]), ['visible', 'nested'], false],
        9 => [HiddenFieldSubject::publicKey(), $map(['public' => ['read' => ['nested']]]), ['nested'], false],
        10 => [HiddenFieldSubject::appUser(5), (object) [], [], false],
        11 => [HiddenFieldSubject::appUser(5), null, [], false],
    ];

    $escape = '/'.preg_quote(chr(92), '/').'u[0-9a-fA-F]{4}/';
    $dataText = json_encode($data);
    $escapeDefects = preg_match($escape, $dataText) === 1 ? [] : ['data'];

    foreach ($rows as $id => [$subject, $acl]) {
        $aclText = $acl === null ? null : json_encode($acl);
        $db->insert('INSERT INTO probe_prb14h (id, data, acl) VALUES (?, ?, ?)', [$id, $dataText, $aclText]);

        if (ProbeTargets::isMariaDb($engine) && $id === 1) {
            $stored = (string) $db->scalar('SELECT CONCAT(CAST(data AS CHAR), CAST(acl AS CHAR)) FROM probe_prb14h WHERE id = 1');
            if (preg_match($escape, $stored) !== 1) {
                $escapeDefects[] = 'mariadb_stored';
            }
        }
    }

    $observed = [];
    $wrong = [];
    $hiddenMatched = [];

    foreach ($rows as $id => [$subject, $acl, $hidden, $poisoned]) {
        foreach ($locations as $term => $keys) {
            $match = ProbeSql::visibleTermMatch('t.data', 't.acl', $term, $subject, $family);
            $result = ProbeReport::attempt(fn () => (bool) $db->scalar(
                "SELECT {$match->sql} FROM probe_prb14h t WHERE t.id = ?",
                [...$match->bindings, $id]
            ));
            $matched = $result['ok'] ?? $result;
            $visible = array_values(array_diff($keys, $hidden));
            $expected = ! $poisoned && $visible !== [];

            $observed["{$id} {$term}"] = ['subject' => $subject->kind, 'hidden' => $hidden, 'poisoned' => $poisoned, 'expected' => $expected, 'matched' => $matched];

            if ($matched !== $expected) {
                $wrong["{$id} {$term}"] = $observed["{$id} {$term}"];
            }
            if ($matched === true && ($poisoned || $visible === [])) {
                $hiddenMatched[] = "{$id} {$term}";
            }
        }
    }

    $carries = collect($db->select('SELECT t.id, '.ProbeSql::carriesHiddenFields('t.acl')->sql.' AS carries FROM probe_prb14h t ORDER BY t.id'))
        ->mapWithKeys(fn ($row) => [(int) $row->id => (bool) $row->carries])->all();

    ProbeReport::observe('PRB-14', $engine, 'redaction', $observed);
    ProbeReport::observe('PRB-14', $engine, 'redaction_carries_hidden_fields', $carries);
    ProbeReport::observe('PRB-14', $engine, 'redaction_mirrors', 'MySqlFamilySearchSql::visibleTermMatch() with a subject at '.ProbeSql::SOURCE);

    expect($escapeDefects)->toBe([], 'data and ACL must be Core-written (escaped), and MariaDB must keep the escapes')
        ->and($hiddenMatched)->toBe([], 'a hidden field or a poisoned row contributed a match')
        ->and($wrong)->toBe([])
        ->and($carries)->toBe(array_map(fn ($id) => $id <= 9, array_combine(array_keys($rows), array_keys($rows))));
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-14');
