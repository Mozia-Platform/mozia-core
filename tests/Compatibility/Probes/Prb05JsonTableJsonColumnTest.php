<?php

use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeTargets;
use Tests\TestCase;

/**
 * PRB-05 -- a JSON-typed JSON_TABLE column keeps each element's type and text (contract 4.3; DB-6).
 *
 * The grant expressions read list elements through `COLUMNS (v JSON PATH '$')` and then
 * ask `JSON_TYPE(v)` and `CAST(v AS CHAR)`. If an engine handed back the unquoted scalar
 * instead of the JSON value, the string "5" would look like the integer 5 and grant
 * access. If this probe fails, DB-6 uses the FOR ORDINALITY fallback, which this probe
 * also exercises so its result is known in advance.
 */
uses(TestCase::class)->group('probes');

afterEach(fn () => ProbeTargets::cleanup());
afterAll(fn () => ProbeReport::write());

it('PRB-05 JSON_TYPE and CAST over a JSON column report the element itself', function (string $engine): void {
    $db = ProbeTargets::connect($engine);

    $doc = '[5, 5.0, "5", true, null, {"a": 1}, [1], 18446744073709551615, -7, "x y"]';

    $column = ProbeReport::attempt(fn () => array_map(fn ($row) => [
        'type' => $row->type,
        'text' => $row->text,
    ], $db->select(
        "SELECT JSON_TYPE(g.v) AS type, CAST(g.v AS CHAR) AS text FROM JSON_TABLE(?, '$[*]' COLUMNS (i FOR ORDINALITY, v JSON PATH '$')) g ORDER BY g.i",
        [$doc]
    )));

    $ordinality = ProbeReport::attempt(fn () => array_map(fn ($row) => [
        'type' => $row->type,
        'text' => $row->text,
    ], $db->select(
        "SELECT JSON_TYPE(JSON_EXTRACT(?, CONCAT('$[', g.i - 1, ']'))) AS type, "
        ."CAST(JSON_EXTRACT(?, CONCAT('$[', g.i - 1, ']')) AS CHAR) AS text "
        ."FROM JSON_TABLE(?, '$[*]' COLUMNS (i FOR ORDINALITY)) g ORDER BY g.i",
        [$doc, $doc, $doc]
    )));

    ProbeReport::observe('PRB-05', $engine, 'json_column', $column);
    ProbeReport::observe('PRB-05', $engine, 'ordinality_fallback', $ordinality);

    $types = ['INTEGER', 'DOUBLE', 'STRING', 'BOOLEAN', 'NULL', 'OBJECT', 'ARRAY',
        ProbeTargets::isMySql($engine) ? 'UNSIGNED INTEGER' : 'INTEGER', 'INTEGER', 'STRING'];

    // Re-pinned after probe run 173 (contract section 8, C4; 4.12 rule 7): the ordinality form
    // is the one every dialect method uses and is asserted. The JSON-typed column form is
    // recorded only: MySQL turns a JSON null element into SQL NULL there.
    foreach (['ordinality_fallback' => $ordinality] as $form => $result) {
        expect($result)->toHaveKey('ok', message: "{$form} errored");
        expect(array_column($result['ok'], 'type'))->toBe($types, "{$form}: element types");

        // The texts the grant compares against: integers in canonical form, strings still quoted.
        expect($result['ok'][0]['text'])->toBe('5', "{$form}: integer text")
            ->and($result['ok'][2]['text'])->toBe('"5"', "{$form}: string text keeps its quotes")
            ->and($result['ok'][7]['text'])->toBe('18446744073709551615', "{$form}: 64-bit text")
            ->and($result['ok'][8]['text'])->toBe('-7', "{$form}: negative text");
    }
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-05');
