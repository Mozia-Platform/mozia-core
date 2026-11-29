<?php

use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeTargets;
use Tests\TestCase;

/**
 * PRB-25 -- record JSON shapes after a round trip through each engine (contract 4.11, G3/G5; DB-21).
 *
 * G5 promises that scalars written through the API come back with the same PHP type and
 * value on every engine. The decode is the same everywhere (json_decode(..., true)); the
 * stored text is not -- pg jsonb and MySQL JSON reparse numbers, MariaDB keeps the text.
 * This pins doubles as PHP's json_encode writes them, and documents today's divergence
 * for maps whose keys are exactly 0..n-1 written out of order: pg and MySQL sort the keys
 * (so they decode as a list), MariaDB keeps insertion order (so they stay an object).
 * G3 removes that divergence by canonicalising such maps on write; this probe is the
 * evidence for why it is needed.
 */
uses(TestCase::class)->group('probes');

afterEach(fn () => ProbeTargets::cleanup());
afterAll(fn () => ProbeReport::write());

/** Store each document and return [label => stored text]. */
function prb25RoundTrip(string $engine, array $documents): array
{
    $db = ProbeTargets::connect($engine);
    ProbeTargets::table($db, $engine, 'probe_prb25', 'id INT PRIMARY KEY, doc '.ProbeTargets::jsonType($engine));

    $text = ProbeTargets::isPg($engine) ? 'doc::text' : 'CAST(doc AS CHAR)';
    $stored = [];
    $id = 0;

    foreach ($documents as $label => $json) {
        $id++;
        $db->insert('INSERT INTO probe_prb25 (id, doc) VALUES (?, ?)', [$id, $json]);
        $stored[$label] = (string) $db->scalar("SELECT {$text} FROM probe_prb25 WHERE id = ?", [$id]);
    }

    return $stored;
}

it('PRB-25 doubles written by json_encode decode to the same PHP float', function (string $engine): void {
    $doubles = [
        'point_one' => 0.1,
        'e_plus_21' => 1.0e+21,
        'e_minus_7' => 1.0e-7,
        'hundred_point_zero' => 100.0,
        'negative_zero' => -0.0,
        'beyond_int64' => 123456789012345680000.0,
        'third' => 1 / 3,
        'max_safe_plus' => 9007199254740993.0,
    ];

    // JSON_PRESERVE_ZERO_FRACTION: without it json_encode writes 100.0 as 100 and -0.0 as -0,
    // an integer before any engine sees it (run 173). What the default flags write -- what
    // Core writes unless it sets the flag -- is recorded next to it for DB-21 (G5).
    $stored = prb25RoundTrip($engine, array_map(fn (float $v) => json_encode(['v' => $v], JSON_PRESERVE_ZERO_FRACTION), $doubles));
    ProbeReport::observe('PRB-25', $engine, 'default_flags_write', array_map(fn (float $v) => json_encode(['v' => $v]), $doubles));

    $observed = [];
    $wrong = [];

    foreach ($doubles as $label => $written) {
        $read = json_decode($stored[$label], true)['v'] ?? null;
        $observed[$label] = [
            'written' => json_encode(['v' => $written], JSON_PRESERVE_ZERO_FRACTION),
            'stored' => $stored[$label],
            'read_type' => get_debug_type($read),
            'read' => is_float($read) ? var_export($read, true) : $read,
            'sign_kept' => is_float($read) && $written === 0.0 ? (fdiv(1, $read) < 0) === (fdiv(1, $written) < 0) : null,
        ];

        if (! is_float($read) || $read !== $written) {
            $wrong[$label] = $observed[$label];
        }
    }

    ProbeReport::observe('PRB-25', $engine, 'doubles', $observed);

    // -0.0 === 0.0 in PHP, so a lost sign is recorded (sign_kept), not failed; G5 canonicalises it on write.
    expect($wrong)->toBe([]);
})->with(ProbeTargets::ALL)->group('PRB-25');

it('PRB-25 out-of-order 0..n-1 key maps: stored text and decoded shape per engine', function (string $engine): void {
    $documents = [
        'in_order' => '{"m": {"0": "a", "1": "b"}}',
        'out_of_order' => '{"m": {"1": "b", "0": "a"}}',
        'out_of_order_three' => '{"m": {"2": "c", "0": "a", "1": "b"}}',
        'out_of_order_eleven' => '{"m": {"10": "k", "9": "j", "8": "i", "7": "h", "6": "g", "5": "f", "4": "e", "3": "d", "2": "c", "1": "b", "0": "a"}}',
        'sparse' => '{"m": {"0": "a", "2": "c"}}',
        'one_based' => '{"m": {"1": "a", "2": "b"}}',
        'zero_padded' => '{"m": {"00": "a", "01": "b"}}',
        'top_level_out_of_order' => '{"1": "b", "0": "a"}',
    ];

    $stored = prb25RoundTrip($engine, $documents);

    $shape = function (string $label, string $text): string {
        $decoded = json_decode($text, true);
        $value = $label === 'top_level_out_of_order' ? $decoded : ($decoded['m'] ?? null);

        return is_array($value) && array_is_list($value) ? 'list' : 'object';
    };

    $observed = [];
    foreach ($stored as $label => $text) {
        $observed[$label] = ['stored' => $text, 'decoded_shape' => $shape($label, $text)];
    }

    ProbeReport::observe('PRB-25', $engine, 'key_maps', $observed);

    $sorts = ! ProbeTargets::isMariaDb($engine);

    expect(array_map(fn ($row) => $row['decoded_shape'], $observed))->toBe([
        'in_order' => 'list',
        'out_of_order' => $sorts ? 'list' : 'object',
        'out_of_order_three' => $sorts ? 'list' : 'object',
        'out_of_order_eleven' => $sorts ? 'list' : 'object',
        'sparse' => 'object',
        'one_based' => 'object',
        'zero_padded' => 'object',
        'top_level_out_of_order' => $sorts ? 'list' : 'object',
    ]);
})->with(ProbeTargets::ALL)->group('PRB-25');
