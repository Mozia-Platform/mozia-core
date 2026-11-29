<?php

use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeTargets;
use Tests\TestCase;

/**
 * PRB-15 -- lowercase mapping for the D1 guaranteed repertoire (contract 4.4; DB-7, rulings Q1 and Q2).
 *
 * D1 defines search as a case-insensitive match after simple lowercase mapping, and
 * guarantees Basic Latin, Latin-1, Latin Extended-A, Greek and Cyrillic. Each engine's
 * mapping is pinned against the Unicode simple mapping (IntlChar):
 *  - pg: `lower()` under the database ctype, and under `COLLATE "und-x-icu"` where ICU is
 *    present (Q2 prefers the latter); `COLLATE "C"` recorded for contrast;
 *  - MySQL family: `LOWER()` under the as_ci collation search uses and under the binary
 *    collation, and the as_ci equality of each upper/lower pair (what M1 relies on).
 *
 * The asserted set is the core of each block; the rest of each Unicode block and the
 * documented exclusions (ß ẞ İ ı ς ǅ) are recorded only.
 */
uses(TestCase::class)->group('probes');

afterEach(fn () => ProbeTargets::cleanup());
afterAll(fn () => ProbeReport::write());

function prb15Lower(int $cp): int
{
    if (class_exists(IntlChar::class)) {
        return (int) IntlChar::tolower($cp);
    }

    $lower = mb_strtolower(mb_chr($cp, 'UTF-8'), 'UTF-8');

    return mb_strlen($lower, 'UTF-8') === 1 ? mb_ord($lower, 'UTF-8') : $cp;
}

/**
 * @return array{core: array<int, int>, extended: array<int, int>}
 */
function prb15Repertoire(): array
{
    $core = array_merge(
        range(0x41, 0x5A),
        array_diff(range(0xC0, 0xDE), [0xD7]),
        array_diff(range(0x100, 0x17F), [0x130]),
        [0x386, 0x388, 0x389, 0x38A, 0x38C, 0x38E, 0x38F],
        array_diff(range(0x391, 0x3AB), [0x3A2]),
        range(0x400, 0x42F),
    );
    $extended = array_diff(array_merge(range(0x370, 0x3FF), range(0x430, 0x4FF)), $core);

    $pairs = fn (array $cps) => collect($cps)
        ->mapWithKeys(fn (int $cp) => [$cp => prb15Lower($cp)])
        ->filter(fn (int $lower, int $cp) => $lower !== $cp)
        ->all();

    return ['core' => $pairs($core), 'extended' => $pairs($extended)];
}

it('PRB-15 lower() maps the guaranteed repertoire as Unicode simple mapping does', function (string $engine): void {
    $db = ProbeTargets::connect($engine);
    ProbeTargets::table($db, $engine, 'probe_prb15', 'cp INT PRIMARY KEY, ch VARCHAR(16) NOT NULL, lo VARCHAR(16) NOT NULL');

    $repertoire = prb15Repertoire();
    $exclusions = [0xDF, 0x1E9E, 0x130, 0x131, 0x3C2, 0x3A3, 0x1C5, 0x1C4];
    $all = $repertoire['core'] + $repertoire['extended'] + array_combine($exclusions, array_map('prb15Lower', $exclusions));

    foreach (array_chunk($all, 100, true) as $chunk) {
        $values = [];
        $bindings = [];
        foreach ($chunk as $cp => $lower) {
            $values[] = '(?, ?, ?)';
            array_push($bindings, $cp, mb_chr($cp, 'UTF-8'), mb_chr($lower, 'UTF-8'));
        }
        $db->insert('INSERT INTO probe_prb15 (cp, ch, lo) VALUES '.implode(', ', $values), $bindings);
    }

    $forms = ProbeTargets::isPg($engine)
        ? ['ctype' => 'lower(ch)', 'icu' => 'lower(ch COLLATE "und-x-icu")', 'c' => 'lower(ch COLLATE "C")']
        : ['as_ci' => 'LOWER(ch COLLATE '.ProbeTargets::asCiCollation($engine).')', 'bin' => 'LOWER(ch COLLATE '.ProbeTargets::binCollation($engine).')'];

    if (! ProbeTargets::isPg($engine)) {
        $forms['as_ci_equal'] = 'CASE WHEN ch COLLATE '.ProbeTargets::asCiCollation($engine).' = lo THEN lo ELSE ch END';
    }

    $observed = [];

    foreach ($forms as $form => $expression) {
        $rows = ProbeReport::attempt(fn () => collect($db->select("SELECT cp, {$expression} AS mapped FROM probe_prb15 ORDER BY cp"))
            ->mapWithKeys(fn ($row) => [(int) $row->cp => (string) $row->mapped])->all());

        if (! isset($rows['ok'])) {
            $observed[$form] = ['error' => $rows];

            continue;
        }

        $diff = fn (array $set) => collect($set)
            ->filter(fn (int $lower, int $cp) => ($rows['ok'][$cp] ?? null) !== mb_chr($lower, 'UTF-8'))
            ->mapWithKeys(fn (int $lower, int $cp) => [sprintf('U+%04X %s', $cp, mb_chr($cp, 'UTF-8')) => [
                'expected' => mb_chr($lower, 'UTF-8'),
                'got' => $rows['ok'][$cp] ?? null,
            ]])->all();

        $observed[$form] = [
            'core_mismatches' => $diff($repertoire['core']),
            'extended_mismatches' => $diff($repertoire['extended']),
            'exclusions' => collect($exclusions)->mapWithKeys(fn (int $cp) => [
                sprintf('U+%04X %s', $cp, mb_chr($cp, 'UTF-8')) => $rows['ok'][$cp] ?? null,
            ])->all(),
        ];
    }

    ProbeReport::observe('PRB-15', $engine, 'core_size', count($repertoire['core']));
    ProbeReport::observe('PRB-15', $engine, 'unicode_source', class_exists(IntlChar::class) ? 'IntlChar '.INTL_ICU_VERSION : 'mbstring');
    ProbeReport::observe('PRB-15', $engine, 'forms', $observed);

    $asserted = ProbeTargets::isPg($engine)
        ? (isset($observed['icu']['error']) ? ['ctype'] : ['ctype', 'icu'])
        : ['as_ci', 'as_ci_equal'];

    foreach ($asserted as $form) {
        expect($observed[$form])->not->toHaveKey('error')
            ->and($observed[$form]['core_mismatches'])->toBe([], "{$form}: core repertoire mismatches");
    }
})->with(ProbeTargets::ALL)->group('PRB-15');
