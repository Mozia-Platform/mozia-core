<?php

use App\Support\Schema\LegacyRelationDeleteRules;
use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeTargets;
use Tests\TestCase;

/**
 * PRB-17 -- relation reference values as numbers on the MySQL family (contract 4.5; DB-8).
 *
 * The A2 reference check counts a JSON number, or a string matching
 * `NUMERIC_STRING_PATTERN`, truncated to an integer. On the MySQL family the value is
 * `n(e) = TRUNCATE(CAST(JSON_UNQUOTE(e) AS DECIMAL(65,30)), 0)` and the pattern is
 * rendered with the explicit whitespace class `[ \t\n\r\x0B\f]` rather than `\s`. This
 * pins both against PHP: the rendered pattern selects exactly the strings PCRE selects
 * with the same explicit class, and `n(e)` equals the integer PHP's `(int)` cast gives.
 */
uses(TestCase::class)->group('probes');

afterEach(fn () => ProbeTargets::cleanup());
afterAll(fn () => ProbeReport::write());

it('PRB-17 the numeric-string rendering and the DECIMAL truncation agree with PHP', function (string $engine): void {
    $db = ProbeTargets::connect($engine);

    $pattern = str_replace('\s', '[ \t\n\r\x0B\f]', LegacyRelationDeleteRules::NUMERIC_STRING_PATTERN);

    $values = [
        '"5"', '"05"', '" 5 "', '"+5"', '"5e0"', '"1e4"', '"5.9"', '".5"', '"\t5\n"', '"5."', '"1E+2"', '"7e-1"',
        '"1e9999"', '"-5"', '"5a"', '""', '" "', '"0x1A"', '"1e"', '"e5"', '" 5"', '"٥"', '"5 5"', '"1e00004"',
        '5', '5.9', '1e4', '5.0', '0.5', '18446744073709551615',
    ];

    $render = ProbeTargets::isMySql($engine) ? "REGEXP_LIKE(JSON_UNQUOTE(g.e), ?, 'c')" : 'JSON_UNQUOTE(g.e) REGEXP ?';
    $bound = ProbeTargets::isMySql($engine) ? $pattern : '(?-i)'.$pattern;

    $rows = ProbeReport::attempt(fn () => $db->select(
        'SELECT g.i, JSON_TYPE(g.e) AS type, JSON_UNQUOTE(g.e) AS text, '
        ."CASE WHEN JSON_TYPE(g.e) = 'STRING' THEN ({$render}) END AS matches, "
        .'CAST(TRUNCATE(CAST(JSON_UNQUOTE(g.e) AS DECIMAL(65,30)), 0) AS CHAR) AS n '
        ."FROM JSON_TABLE(?, '$[*]' COLUMNS (i FOR ORDINALITY, e JSON PATH '$')) g ORDER BY g.i",
        [$bound, '['.implode(', ', $values).']']
    ));

    expect($rows)->toHaveKey('ok');

    $observed = [];
    $wrong = [];

    foreach ($rows['ok'] as $row) {
        $literal = $values[(int) $row->i - 1];
        $php = json_decode($literal);
        $isString = is_string($php);
        $phpMatches = $isString ? preg_match('/'.$pattern.'/', $php) === 1 : null;
        $counted = $isString ? $phpMatches : true;
        $phpInt = $counted ? (int) $php : null;

        $observed[$literal] = [
            'type' => $row->type,
            'sql_matches' => $row->matches === null ? null : (bool) $row->matches,
            'php_matches' => $phpMatches,
            'sql_n' => $row->n,
            'php_int' => $phpInt,
        ];

        // n(e) is asserted only where the value counts and PHP's (int) is exact (|x| < 2^53, finite).
        $exact = $counted && is_numeric($php) && abs((float) $php) < 2 ** 53;
        // TRUNCATE(x, 0) may keep the DECIMAL scale in its text ('5.000...'); compare the integer part.
        $sqlInt = $row->n === null ? null : preg_replace('/\.0*$/', '', (string) $row->n);
        if ($observed[$literal]['sql_matches'] !== $phpMatches || ($exact && $sqlInt !== (string) $phpInt)) {
            $wrong[$literal] = $observed[$literal];
        }
    }

    ProbeReport::observe('PRB-17', $engine, 'rendered_pattern', $bound);
    ProbeReport::observe('PRB-17', $engine, 'values', $observed);

    expect($wrong)->toBe([]);
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-17');
