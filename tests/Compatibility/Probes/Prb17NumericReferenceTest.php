<?php

use App\Support\Database\Dialect\SqlFragment;
use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeSql;
use Tests\Compatibility\ProbeTargets;
use Tests\TestCase;

/**
 * PRB-17 -- the A2 relation reference check on the MySQL family, as DB-8 runs it (contract 4.5; DB-8, DB-8b).
 *
 * Mirrors MySqlFamilyRelationReferenceSql::referencesId() as of ddb601b (integration
 * 280cacc) -- names(), number(), compose(), memberPath(), numericStringPattern() and
 * numericStringTrimPattern() (both ended by `\z`, not `$`, through endOfInput()), copied
 * in ProbeSql: JSON_TYPE first; a list read through JSON_TABLE ordinality and re-extracted;
 * an object with keys exactly "0".."n-1" read as the list it represents (PGC-11), both of
 * its JSON_TABLE documents guarded by CASE ... ELSE '[]'; a string counted when it REGEXPs
 * the pattern, its whitespace stripped with REGEXP_REPLACE before the DECIMAL(65,30) cast.
 *
 * `\z` matters because ICU's `$` (MySQL) also matches before a final U+0085, U+2028 or
 * U+2029: "5" followed by one of them must name nothing, as is_numeric() says.
 *
 * The oracle is LegacyRelationDeleteRules::referencedIds() at 280cacc (copied below), over
 * the value json_decode reads back from the engine. Every string is written as Core writes
 * it (json_encode), so control characters such as \v and \f reach storage as escapes.
 * For each value and shape, referencesId(t) must be true exactly for the ids the oracle
 * names, over a fixed set of targets plus those ids.
 */
uses(TestCase::class)->group('probes');

afterEach(fn () => ProbeTargets::cleanup());
afterAll(fn () => ProbeReport::write());

/** LegacyRelationDeleteRules::referencedIds() with isIndexKeyed(), at 280cacc. */
function prb17ReferencedIds(mixed $value): array
{
    $indexKeyed = function (array $value): bool {
        if (array_is_list($value)) {
            return true;
        }

        $keys = array_keys($value);
        sort($keys);

        return $keys === range(0, count($value) - 1);
    };

    $values = is_array($value) ? ($indexKeyed($value) ? array_values($value) : []) : [$value];
    $ids = [];

    foreach ($values as $id) {
        if (is_numeric($id) && (int) $id > 0) {
            $ids[(int) $id] = (int) $id;
        }
    }

    return array_values($ids);
}

it('PRB-17 DB-8 referencesId() names exactly the ids PHP names, for every value and shape', function (string $engine): void {
    $db = ProbeTargets::connect($engine);
    ProbeTargets::table($db, $engine, 'probe_prb17', 'id INT PRIMARY KEY, data JSON NOT NULL');

    // JSON literals of the referencing value. Strings go through json_encode, as Core writes them.
    $strings = [
        '5', '05', ' 5 ', '+5', '5e0', '1e4', '5.9', '.5', "\t5\n", "\v5\f", "\f10\v", '5.', '1E+2', '7e-1',
        '1e9999', '-5', '5a', '', ' ', '0x1A', '1e', 'e5', mb_chr(0xA0, 'UTF-8').'5', mb_chr(0x665, 'UTF-8'),
        '5 5', '1e00004', '10', ' 10 ', "5\r\n",
        // ICU's `$` matches before these; DB-8b's `\z` must not (QA2-DB8-1).
        '5'.mb_chr(0x85, 'UTF-8'), '5'.mb_chr(0x2028, 'UTF-8'), '5'.mb_chr(0x2029, 'UTF-8'),
        mb_chr(0x2028, 'UTF-8').'5', "5\n".mb_chr(0x85, 'UTF-8'),
    ];
    $literals = array_map(fn (string $s) => json_encode($s), $strings);
    array_push($literals, '5', '5.9', '1e4', '5.0', '0.5', '10', '18446744073709551615', 'true', 'null', '[5]', '{"0": 5}');

    $shapes = [
        'scalar' => fn (string $l) => '{"f": '.$l.'}',
        'list' => fn (string $l) => '{"f": ["x", '.$l.']}',
        'index_keyed_object' => fn (string $l) => '{"f": {"1": '.$l.', "0": "x"}}',
        'other_object' => fn (string $l) => '{"f": {"a": '.$l.'}}',
    ];

    $n = ProbeSql::number(new SqlFragment("JSON_EXTRACT(data, '\$.\"f\"')"));
    $id = 0;
    $observed = [];
    $wrong = [];

    foreach ($literals as $literal) {
        foreach ($shapes as $shape => $build) {
            $id++;
            $doc = $build($literal);
            $db->insert('INSERT INTO probe_prb17 (id, data) VALUES (?, ?)', [$id, $doc]);

            $stored = (string) $db->scalar('SELECT CAST(data AS CHAR) FROM probe_prb17 WHERE id = ?', [$id]);
            $oracle = prb17ReferencedIds(json_decode($stored, true)['f'] ?? null);

            $named = [];
            foreach (array_unique([5, 10, 100, 10000, ...$oracle]) as $target) {
                $references = ProbeSql::referencesId('t.data', 'f', $target);
                $result = ProbeReport::attempt(fn () => (int) $db->scalar(
                    "SELECT COUNT(*) FROM probe_prb17 t WHERE t.id = ? AND {$references->sql}",
                    [$id, ...$references->bindings]
                ) === 1);
                $named[$target] = $result['ok'] ?? $result;
            }

            $row = [
                'stored' => $stored,
                'oracle_ids' => $oracle,
                'sql_names' => $named,
            ];

            if ($shape === 'scalar') {
                $row['n'] = ProbeReport::attempt(fn () => $db->scalar("SELECT CAST(({$n->sql}) AS CHAR) FROM probe_prb17 WHERE id = ?", [...$n->bindings, $id]));
            }

            $observed["{$shape} {$literal}"] = $row;

            foreach ($named as $target => $sql) {
                if ($sql !== in_array($target, $oracle, true)) {
                    $wrong["{$shape} {$literal}"] = $row;
                    break;
                }
            }
        }
    }

    ProbeReport::observe('PRB-17', $engine, 'mirrors', 'MySqlFamilyRelationReferenceSql::referencesId() at '.ProbeSql::SOURCE.' (DB-8b ddb601b)');
    ProbeReport::observe('PRB-17', $engine, 'patterns', [ProbeSql::numericStringPattern(), ProbeSql::numericStringTrimPattern()]);
    ProbeReport::observe('PRB-17', $engine, 'values', $observed);

    expect($wrong)->toBe([]);
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-17');
