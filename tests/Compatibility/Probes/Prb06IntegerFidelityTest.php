<?php

use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeTargets;
use Tests\TestCase;

/**
 * PRB-06 -- `is_int` fidelity: the SQL integer test against PHP over the read-back value (DB-6 oracle).
 *
 * The record ACL grants an id only to a JSON integer equal to the principal id; the PHP
 * model (`RecordReadScope::allows()`) decides the same with `is_int` after json_decode.
 * The differential test compares SQL with that oracle over the record as each engine
 * stores it (contract rule 5). This probe pins that the two agree for each spelling that
 * can reach storage: pg and MySQL normalise numbers, MariaDB keeps the literal text.
 *
 * For each stored value the target id is the integer PHP would see if the value were an
 * integer; SQL and PHP must then both grant or both deny.
 */
uses(TestCase::class)->group('probes');

afterEach(fn () => ProbeTargets::cleanup());
afterAll(fn () => ProbeReport::write());

/**
 * @param  array<string, array{0: string, 1: int}>  $cases  label => [stored JSON value, target id]
 * @return array<string, array{stored: string|null, decoded: string, php_grants: bool, sql_grants: bool|array}>
 */
function prb06Compare(string $engine, array $cases): array
{
    $db = ProbeTargets::connect($engine);
    ProbeTargets::table($db, $engine, 'probe_prb06', 'id INT PRIMARY KEY, label VARCHAR(32), doc '.ProbeTargets::jsonType($engine));

    $predicate = ProbeTargets::isPg($engine)
        ? "jsonb_typeof(doc->'v') = 'number' AND (doc->'v')::text = ?"
        // DB-6's id test (principalIdGrant()), form B on the type name (contract 4.12).
        : "CAST(JSON_TYPE(JSON_EXTRACT(doc, '$.\"v\"')) AS BINARY) IN ('INTEGER', 'UNSIGNED INTEGER') AND CAST(JSON_EXTRACT(doc, '$.\"v\"') AS CHAR) = ?";

    $id = 0;
    $observed = [];

    foreach ($cases as $label => [$literal, $target]) {
        $id++;
        $db->insert('INSERT INTO probe_prb06 (id, label, doc) VALUES (?, ?, ?)', [$id, $label, '{"v": '.$literal.'}']);

        $stored = $db->scalar('SELECT '.(ProbeTargets::isPg($engine) ? 'doc::text' : 'CAST(doc AS CHAR)').' FROM probe_prb06 WHERE id = ?', [$id]);
        $value = json_decode((string) $stored, true)['v'] ?? null;

        $sql = ProbeReport::attempt(fn () => (int) $db->scalar("SELECT COUNT(*) FROM probe_prb06 WHERE id = ? AND {$predicate}", [$id, (string) $target]) === 1);

        $observed[$label] = [
            'stored' => $stored,
            'decoded' => get_debug_type($value).' '.var_export($value, true),
            'php_grants' => $value === $target,
            'sql_grants' => $sql['ok'] ?? $sql,
        ];
    }

    return $observed;
}

it('PRB-06 SQL and PHP agree on integer-ness for the spellings Core can store', function (string $engine): void {
    $observed = prb06Compare($engine, [
        'int' => ['5', 5],
        'float_5.0' => ['5.0', 5],
        'exp_1e2' => ['1e2', 100],
        'string_5' => ['"5"', 5],
        'negative' => ['-5', -5],
        'int64_max' => ['9223372036854775807', PHP_INT_MAX],
        'beyond_int64' => ['9223372036854775808', PHP_INT_MAX],
        'float_5.5' => ['5.5', 5],
        'bool' => ['true', 1],
    ]);

    ProbeReport::observe('PRB-06', $engine, 'canonical', $observed);

    foreach ($observed as $label => $row) {
        expect($row['sql_grants'])->toBe($row['php_grants'], "{$label}: SQL and PHP disagree");
    }
})->with(ProbeTargets::ALL)->group('PRB-06');

it('PRB-06 SQL and PHP agree on integer-ness for zero as Core writes it; negative-zero spellings recorded', function (string $engine): void {
    // Re-pinned after probe run 173 (contract section 8, C5). Agreement is asserted for what
    // Core writes: `0`, which is also what G5 canonicalises -0.0 to. A verbatim `-0` or `-0.0`
    // written by another client is recorded only: MariaDB keeps "-0", so its CAST text is
    // "-0" and SQL denies id 0 where PHP's int 0 grants it, but no principal has id 0.
    $observed = prb06Compare($engine, [
        'minus_zero' => ['-0', 0],
        'minus_zero_float' => ['-0.0', 0],
        'zero' => ['0', 0],
    ]);

    ProbeReport::observe('PRB-06', $engine, 'negative_zero', $observed);

    expect($observed['zero']['sql_grants'])->toBe($observed['zero']['php_grants'], 'zero: SQL and PHP disagree');

    // The recorded spellings must still run (a refused statement is not an engine fact).
    foreach (['minus_zero', 'minus_zero_float'] as $label) {
        expect(is_bool($observed[$label]['sql_grants']))->toBe(true, "{$label}: the SQL integer test did not run");
    }
})->with(ProbeTargets::ALL)->group('PRB-06');
