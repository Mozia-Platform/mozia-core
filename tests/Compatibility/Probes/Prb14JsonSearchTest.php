<?php

use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeTargets;
use Tests\TestCase;

/**
 * PRB-14 -- search option M1: JSON_SEARCH under an accent-sensitive, case-insensitive collation (contract 4.4, D1; DB-7, ruling Q1).
 *
 * M1 matches the term against the string scalars under one top-level field with
 * `JSON_SEARCH(<field value>, 'one', ? COLLATE <as_ci>, '!') IS NOT NULL`, where `?` is the
 * term escaped for LIKE with `!` and wrapped in `%`. It is the preferred option only if:
 *  - it is case-insensitive and accent-sensitive;
 *  - `!` escapes `%`, `_` and itself;
 *  - it reads string scalars at any depth, and never key names, numbers or booleans;
 *  - on MariaDB it matches the unescaped text of a string stored with \u escapes
 *    (MariaDB keeps json_encode's escapes verbatim).
 * Ruling Q1: if this fails on an engine together with PRB-15, M3 is escalated.
 *
 * The D1 rules M1 might bend through UCA (canonical equivalence, width, ignorables, ß)
 * are a separate test, so the core verdict stays unambiguous.
 */
uses(TestCase::class)->group('probes');

afterEach(fn () => ProbeTargets::cleanup());
afterAll(fn () => ProbeReport::write());

/** The term as SearchSql passes it: LIKE-escaped with `!`, wrapped in `%`. */
function prb14Like(string $term): string
{
    return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';
}

/**
 * @param  array<string, array{0: string, 1: string, 2: bool}>  $cases  label => [field value as JSON, term, expected]
 * @return array<string, array{expected: bool, matched: bool|array}>
 */
function prb14Run(string $engine, array $cases): array
{
    $db = ProbeTargets::connect($engine);
    ProbeTargets::table($db, $engine, 'probe_prb14', 'id INT PRIMARY KEY, data JSON');
    $collation = ProbeTargets::asCiCollation($engine);

    $sql = 'SELECT JSON_SEARCH(JSON_EXTRACT(data, CONCAT(\'$.\', JSON_QUOTE(\'f\'))), \'one\', ? COLLATE '.$collation.', \'!\') IS NOT NULL '
        .'FROM probe_prb14 WHERE id = ?';

    $observed = [];
    $id = 0;

    foreach ($cases as $label => [$value, $term, $expected]) {
        $id++;
        // Written as text so MariaDB stores exactly these bytes, \u escapes included.
        $db->insert('INSERT INTO probe_prb14 (id, data) VALUES (?, ?)', [$id, '{"f": '.$value.'}']);

        $result = ProbeReport::attempt(fn () => (bool) $db->scalar($sql, [prb14Like($term), $id]));

        $observed[$label] = ['expected' => $expected, 'matched' => $result['ok'] ?? $result];
    }

    return $observed;
}

it('PRB-14 M1 matches string scalars case-insensitively and accent-sensitively', function (string $engine): void {
    $observed = prb14Run($engine, [
        'case_folding_latin1' => ['"Élan vital"', 'élan', true],
        'case_folding_ascii' => ['"Hello World"', 'hELLO w', true],
        'accent_sensitive' => ['"Élan"', 'elan', false],
        'nested_array_string' => ['{"deep": ["x", {"deeper": "Needle here"}]}', 'needle', true],
        'top_level_string' => ['"plain"', 'lai', true],
        'number_not_searched' => ['{"n": 12345}', '234', false],
        'number_top_level' => ['12345', '234', false],
        'boolean_not_searched' => ['{"b": true}', 'true', false],
        'null_not_searched' => ['{"z": null}', 'null', false],
        'nested_key_not_searched' => ['{"secretkey": "v"}', 'secret', false],
        'escaped_percent' => ['"50% off"', '50%', true],
        'escaped_percent_literal' => ['"500 off"', '50%', false],
        'escaped_underscore' => ['"a_b"', 'a_b', true],
        'escaped_underscore_literal' => ['"axb"', 'a_b', false],
        'escaped_bang' => ['"wow!"', 'w!', true],
        'escaped_bang_literal' => ['"wow"', 'w!', false],
        'stored_u_escape_lower' => ['"été"', 'été', true],
        'stored_u_escape_upper_term' => ['"été"', 'ÉTÉ', true],
        'stored_raw_utf8' => ['"été"', 'ÉTÉ', true],
        'greek' => ['"ΑΒΓ δέλτα"', 'αβγ ΔΈΛΤΑ', true],
        'cyrillic' => ['"ПРИВЕТ мир"', 'привет МИР', true],
        'latin_ext_a' => ['"ŁÓDŹ"', 'łódź', true],
        'emoji_literal' => ['"hi 😀 there"', '😀', true],
        'stored_surrogate_pair' => ['"hi 😀"', '😀', true],
        'no_match' => ['"abc"', 'abd', false],
        'quote_in_term' => ['"say \"hi\""', '"hi"', true],
        'backslash_in_term' => ['"a\\\\b"', 'a\\b', true],
    ]);

    ProbeReport::observe('PRB-14', $engine, 'm1', $observed);

    $wrong = array_filter($observed, fn ($row) => $row['matched'] !== $row['expected']);

    expect($wrong)->toBe([]);
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-14');

it('PRB-14 M1 against the D1 rules UCA may bend', function (string $engine): void {
    $observed = prb14Run($engine, [
        // D1 rule 2: no normalisation.
        'precomposed_vs_decomposed' => ['"café"', "cafe\u{0301}", false],
        'decomposed_vs_precomposed' => ['"café"', 'café', false],
        // D1 rule 3: width-sensitive.
        'fullwidth_vs_ascii' => ['"ＡＢＣ"', 'abc', false],
        // D1 rule 3: default-ignorable code points are literal.
        'soft_hyphen' => ['"ab­cd"', 'abcd', false],
        'zero_width_joiner' => ['"ab‍cd"', 'abcd', false],
        // D1 rule 5 exclusions: recorded only (engine-dependent by definition).
        'sharp_s_vs_ss' => ['"straße"', 'strasse', false],
        'dotless_i' => ['"ılık"', 'ilik', false],
    ]);

    ProbeReport::observe('PRB-14', $engine, 'd1_rules', $observed);

    $asserted = array_diff_key($observed, ['sharp_s_vs_ss' => true, 'dotless_i' => true]);
    $wrong = array_filter($asserted, fn ($row) => $row['matched'] !== $row['expected']);

    expect($wrong)->toBe([]);
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-14');
