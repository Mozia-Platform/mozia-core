<?php

use Illuminate\Database\Connection;
use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeTargets;
use Tests\TestCase;

/**
 * PRB-13 -- the `$regex` execution limit and the error codes it is classified by (contract 4.2; DB-5).
 *
 * `SessionSql::withStatementTimeout` sets a per-statement limit, runs the read and
 * restores the session value on success and on error. This pins, per engine:
 *  - a slow SELECT under the limit fails with the code `QueryErrorClassifier` maps to
 *    StatementTimeout (pg 57014, MySQL 3024, MariaDB 1969);
 *  - the session value can be restored afterwards, after both outcomes;
 *  - the codes for a malformed pattern (pg 2201B, MySQL ICU 3684-3700, MariaDB 1139) and
 *    for an ICU regex time-out (expected 3699; recorded with whatever ICU reports).
 *
 * The slow statement is a filtered 10^8-row cross join: no engine short-circuits it, and
 * it needs no sleep function, which max_execution_time does not interrupt with an error.
 */
uses(TestCase::class)->group('probes');

afterEach(fn () => ProbeTargets::cleanup());
afterAll(fn () => ProbeReport::write());

const PRB13_LIMIT_MS = 300;

function prb13SlowQuery(): string
{
    $aliases = range('a', 'h');
    $from = implode(', ', array_map(fn ($t) => "probe_prb13 {$t}", $aliases));
    $sum = implode(' + ', array_map(fn ($t) => "{$t}.n", $aliases));

    return "SELECT COUNT(*) FROM {$from} WHERE {$sum} = 71";
}

/**
 * The contract's read-set-run-restore sequence for one engine.
 *
 * @return array{before: mixed, outcome: array, after: mixed}
 */
function prb13WithLimit(Connection $db, string $engine, string $sql): array
{
    if (ProbeTargets::isPg($engine)) {
        $before = $db->scalar("SELECT current_setting('statement_timeout')");
        $outcome = ProbeReport::attempt(fn () => $db->transaction(function () use ($db, $sql, $before) {
            $db->select("SELECT set_config('statement_timeout', ?, true)", [PRB13_LIMIT_MS.'ms']);
            $value = $db->scalar($sql);
            $db->select("SELECT set_config('statement_timeout', ?, true)", [$before]);

            return $value;
        }));

        return ['before' => $before, 'outcome' => $outcome, 'after' => $db->scalar("SELECT current_setting('statement_timeout')")];
    }

    [$variable, $value] = ProbeTargets::isMySql($engine)
        ? ['max_execution_time', PRB13_LIMIT_MS]
        : ['max_statement_time', PRB13_LIMIT_MS / 1000];

    $before = $db->scalar("SELECT @@SESSION.{$variable}");

    try {
        $db->statement("SET SESSION {$variable} = {$value}");
        $outcome = ProbeReport::attempt(fn () => $db->scalar($sql));
    } finally {
        $db->statement("SET SESSION {$variable} = {$before}");
    }

    return ['before' => $before, 'outcome' => $outcome, 'after' => $db->scalar("SELECT @@SESSION.{$variable}")];
}

it('PRB-13 a slow SELECT under the limit raises the timeout code and the session value is restored', function (string $engine): void {
    $db = ProbeTargets::connect($engine);
    ProbeTargets::table($db, $engine, 'probe_prb13', 'n INT NOT NULL');
    $db->insert('INSERT INTO probe_prb13 (n) VALUES (0), (1), (2), (3), (4), (5), (6), (7), (8), (9)');

    $timeout = prb13WithLimit($db, $engine, prb13SlowQuery());
    $success = prb13WithLimit($db, $engine, 'SELECT COUNT(*) FROM probe_prb13');

    ProbeReport::observe('PRB-13', $engine, 'timeout', $timeout);
    ProbeReport::observe('PRB-13', $engine, 'success', $success);

    $expected = match (true) {
        ProbeTargets::isPg($engine) => ['sqlstate', '57014'],
        ProbeTargets::isMySql($engine) => ['error', 3024],
        default => ['error', 1969],
    };

    expect($timeout['outcome'][$expected[0]] ?? null)->toBe($expected[1])
        ->and((string) $timeout['after'])->toBe((string) $timeout['before'])
        ->and($success['outcome'])->toBe(['ok' => 10])
        ->and((string) $success['after'])->toBe((string) $success['before']);
})->with(ProbeTargets::ALL)->group('PRB-13');

it('PRB-13 a malformed pattern and a runaway pattern raise the classified codes', function (string $engine): void {
    $db = ProbeTargets::connect($engine);

    $match = match (true) {
        ProbeTargets::isPg($engine) => fn (string $subject, string $pattern) => $db->scalar('SELECT CAST(? AS text) ~ CAST(? AS text)', [$subject, $pattern]),
        ProbeTargets::isMySql($engine) => fn (string $subject, string $pattern) => $db->scalar("SELECT REGEXP_LIKE(?, ?, 'c')", [$subject, $pattern]),
        default => fn (string $subject, string $pattern) => $db->scalar('SELECT ? REGEXP ?', [$subject, $pattern]),
    };

    // Every one of these is a portable pattern except the first: catastrophic backtracking is
    // inside the subset, which is why the limit exists.
    $observed = [
        'malformed' => ProbeReport::attempt(fn () => $match('a', '(')),
        'runaway' => ProbeReport::attempt(fn () => $match(str_repeat('a', 64).'!', '^(a+)+$')),
        'runaway_nested' => ProbeReport::attempt(fn () => $match(str_repeat('a', 40).'b', '^((a|aa)+)+$')),
    ];

    if (ProbeTargets::isMySql($engine)) {
        $observed['regexp_time_limit'] = ProbeReport::attempt(fn () => $db->scalar('SELECT @@GLOBAL.regexp_time_limit'));
        $observed['regexp_stack_limit'] = ProbeReport::attempt(fn () => $db->scalar('SELECT @@GLOBAL.regexp_stack_limit'));
    }

    foreach ($observed as $key => $value) {
        ProbeReport::observe('PRB-13', $engine, $key, $value);
    }

    if (ProbeTargets::isPg($engine)) {
        expect($observed['malformed']['sqlstate'] ?? null)->toBe('2201B');
    } elseif (ProbeTargets::isMySql($engine)) {
        expect($observed['malformed']['error'] ?? 0)->toBeGreaterThanOrEqual(3684)->toBeLessThanOrEqual(3700);
    } else {
        expect($observed['malformed']['error'] ?? null)->toBe(1139);
    }
})->with(ProbeTargets::ALL)->group('PRB-13');

/*
 * DB-5 (26a3cf1) tests its limit with SLEEP() inside a query, because SLEEP() alone returns
 * 1 when interrupted instead of failing. This pins that form: under the limit, a query that
 * calls SLEEP() per row fails with the timeout code on both engines, while a bare
 * SELECT SLEEP() is only recorded.
 */
it('PRB-13 SLEEP() inside a query fails with the timeout code', function (string $engine): void {
    $db = ProbeTargets::connect($engine);
    ProbeTargets::table($db, $engine, 'probe_prb13s', 'id INT PRIMARY KEY');
    $db->insert('INSERT INTO probe_prb13s (id) VALUES (1)');

    $inQuery = prb13WithLimit($db, $engine, 'SELECT COUNT(*) AS c FROM probe_prb13s WHERE SLEEP(3) = 0');
    $bare = prb13WithLimit($db, $engine, 'SELECT SLEEP(3)');

    ProbeReport::observe('PRB-13', $engine, 'sleep_in_query', $inQuery);
    ProbeReport::observe('PRB-13', $engine, 'sleep_bare', $bare);

    expect($inQuery['outcome']['error'] ?? null)->toBe(ProbeTargets::isMySql($engine) ? 3024 : 1969)
        ->and((string) $inQuery['after'])->toBe((string) $inQuery['before'])
        ->and((string) $bare['after'])->toBe((string) $bare['before']);
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-13');

/*
 * MariaDB reports every PCRE2 problem as 1139 (ER_REGEXP_ERROR). Probe run 173 (C2) found
 * that a runaway pattern is NOT an error: the match limit gives Warning 1139 "Regex error
 * 'match limit exceeded'" and the row reads as no match. That is now asserted as the
 * engine fact DB-5b relies on (contract 4.2, section 8 C2): MySqlFamilyRegexSql::
 * raiseSuppressedFailure() reads the warnings after every $regex statement and answers 422.
 * Every runaway case must therefore come back as 0 with a 1139 limit warning -- never a
 * silent 0 without one -- and a malformed pattern must still be the error 1139 without a
 * limit message.
 */
it('PRB-13 MariaDB PCRE2: a runaway pattern warns 1139 with a limit message; a malformed one errors without', function (string $engine): void {
    $db = ProbeTargets::connect($engine);
    $limitMessage = '/limit|recursion|stack|depth|heap/i';

    $run = function (string $subject, string $pattern) use ($db): array {
        $result = ProbeReport::attempt(fn () => (int) $db->scalar('SELECT ? REGEXP ?', [$subject, $pattern]));
        $warnings = array_map(fn ($row) => (array) $row, $db->select('SHOW WARNINGS'));

        return $result + ['warnings' => $warnings];
    };

    $runaway = [
        'nested_plus' => $run(str_repeat('a', 30).'!', '(?-imsx)^(?:a+)+\z'),
        'nested_alternation' => $run(str_repeat('a', 40).'b', '(?-imsx)^(?:(?:a|aa)+)+\z'),
        'long_nested_star' => $run(str_repeat('ab', 3000).'!', '(?-imsx)^(?:(?:ab)*)*\z'),
    ];
    $malformed = $run('a', '(?-imsx)(');

    // The classifier reads the driver's message (errorInfo[2]) when it has one.
    $text = fn (array $r) => (string) ($r['driver_message'] ?? $r['message'] ?? '');
    $limitWarning = fn (array $r) => array_filter(
        $r['warnings'],
        fn (array $w) => (int) ($w['Code'] ?? 0) === 1139 && preg_match($limitMessage, (string) ($w['Message'] ?? '')) === 1,
    ) !== [];

    // Each runaway case must be the C2 shape: result 0 and a 1139 limit warning.
    $notC2 = array_keys(array_filter($runaway, fn (array $r) => ! (array_key_exists('ok', $r) && $r['ok'] === 0 && $limitWarning($r))));

    ProbeReport::observe('PRB-13', $engine, 'pcre2_runaway', $runaway);
    ProbeReport::observe('PRB-13', $engine, 'pcre2_malformed', $malformed);

    expect($notC2)->toBe([], 'a runaway pattern did not answer 0 with Warning 1139 (limit), which DB-5b reads')
        ->and($malformed['error'] ?? null)->toBe(1139)
        ->and(preg_match($limitMessage, $text($malformed)))->toBe(0);
})->with(['mariadb1011', 'mariadb114'])->group('PRB-13');
