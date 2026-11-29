<?php

use Illuminate\Database\Connection;
use PHPUnit\Framework\Assert;
use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeTargets;
use Tests\TestCase;

/**
 * PRB-26 -- what DB-9's race tests read to know a session is waiting (DB-9 0f69809, QA2-DB9-5).
 *
 * tests/Support/RaceLocks.php on the MySQL family:
 *  - barrier waits: a child blocked in `select GET_LOCK('<name>', 120)` is counted with
 *    `select count(*) from information_schema.PROCESSLIST where ID <> CONNECTION_ID() and
 *    STATE = 'User lock' and INFO like ?` (waitingOn());
 *  - row-lock waits: `information_schema.INNODB_TRX` with trx_state 'LOCK WAIT', for the
 *    child's connection id (waitsForRowLock()) or by its FOR UPDATE query text
 *    (waitingForUpdate()); reading INNODB_TRX needs the PROCESS privilege, which the CI
 *    jobs grant to the test user;
 *  - releaseAll(): `select RELEASE_ALL_LOCKS()`.
 * The queries below are those texts. A real second session is needed to block, so the
 * probe starts a child PHP process, as the race tests do, and observes it from here.
 */
uses(TestCase::class)->group('probes');

afterEach(fn () => ProbeTargets::cleanup());
afterAll(fn () => ProbeReport::write());

/**
 * Start a child PHP process that connects to $db's server, prints its CONNECTION_ID() on
 * the first line of stdout, runs $statements in order and prints each result.
 *
 * @return array{process: resource, pipes: array, id: int}
 */
function prb26Child(Connection $db, array $statements): array
{
    $config = $db->getConfig();
    $code = <<<'PHP'
        $pdo = new PDO(getenv('C_DSN'), getenv('C_USER'), getenv('C_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        echo $pdo->query('select CONNECTION_ID()')->fetchColumn(), "\n";
        fflush(STDOUT);
        foreach (json_decode(getenv('C_SQL'), true) as $sql) {
            try {
                $st = $pdo->query($sql);
                echo json_encode($st->columnCount() > 0 ? $st->fetchAll(PDO::FETCH_NUM) : true), "\n";
            } catch (Throwable $e) {
                echo json_encode(['error' => $e->getMessage()]), "\n";
            }
            fflush(STDOUT);
        }
        PHP;

    $env = [
        'C_DSN' => "mysql:host={$config['host']};port={$config['port']};dbname={$config['database']}",
        'C_USER' => $config['username'],
        'C_PASS' => $config['password'],
        'C_SQL' => json_encode($statements),
        'PATH' => (string) getenv('PATH'),
    ];

    $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    if (! is_resource($process)) {
        Assert::fail('could not start the child PHP process');
    }

    $id = (int) trim((string) fgets($pipes[1]));

    return ['process' => $process, 'pipes' => $pipes, 'id' => $id];
}

/** The child's remaining output, after it exits (bounded). */
function prb26Finish(array $child, int $seconds = 25): array
{
    $deadline = microtime(true) + $seconds;
    $lines = [];
    stream_set_blocking($child['pipes'][1], false);

    while (microtime(true) < $deadline) {
        while (($line = fgets($child['pipes'][1])) !== false) {
            $lines[] = json_decode(trim($line), true);
        }

        if (! proc_get_status($child['process'])['running']) {
            while (($line = fgets($child['pipes'][1])) !== false) {
                $lines[] = json_decode(trim($line), true);
            }
            break;
        }

        usleep(50_000);
    }

    if (proc_get_status($child['process'])['running']) {
        proc_terminate($child['process']);
        $lines[] = ['error' => 'child still running; terminated'];
    }

    $lines[] = ['stderr' => trim((string) stream_get_contents($child['pipes'][2]))];
    proc_close($child['process']);

    return $lines;
}

/** Poll $read until it returns a truthy value or $seconds pass; the last value read. */
function prb26Poll(callable $read, float $seconds = 10.0): mixed
{
    $deadline = microtime(true) + $seconds;

    do {
        $value = $read();
        if ($value) {
            return $value;
        }
        usleep(50_000);
    } while (microtime(true) < $deadline);

    return $value;
}

it('PRB-26 a GET_LOCK waiter shows as User lock and RELEASE_ALL_LOCKS releases it', function (string $engine): void {
    $holder = ProbeTargets::connect($engine);
    $observer = ProbeTargets::connect($engine, 'b');
    $name = 'mozia_probe_prb26_'.bin2hex(random_bytes(4));

    $held = (int) $holder->scalar("select GET_LOCK('{$name}', 0)");
    $child = prb26Child($holder, ["select GET_LOCK('{$name}', 20)", "select RELEASE_LOCK('{$name}')"]);

    try {
        // RaceLocks::waitingOn()
        $waiting = ProbeReport::attempt(fn () => prb26Poll(fn () => (int) $observer->scalar(
            "select count(*) from information_schema.PROCESSLIST where ID <> CONNECTION_ID() and STATE = 'User lock' and INFO like ?",
            ['%'.$name.'%']
        )));
        $childState = $observer->scalar('select STATE from information_schema.PROCESSLIST where ID = ?', [$child['id']]);

        // RaceLocks::releaseAll()
        $released = ProbeReport::attempt(fn () => (int) $holder->scalar('select RELEASE_ALL_LOCKS()'));
    } finally {
        $output = prb26Finish($child);
        $holder->select('select RELEASE_ALL_LOCKS()');
    }

    $observed = [
        'holder_got_lock' => $held,
        'child_connection_id' => $child['id'],
        'waiting_on_count' => $waiting,
        'child_processlist_state' => $childState,
        'release_all_locks' => $released,
        'child_output' => $output,
    ];
    ProbeReport::observe('PRB-26', $engine, 'user_lock', $observed);

    expect($held)->toBe(1)
        ->and($waiting)->toBe(['ok' => 1])
        ->and($childState)->toBe('User lock')
        ->and($released)->toBe(['ok' => 1])
        ->and((int) ($output[0][0][0] ?? 0))->toBe(1, 'the child gets the lock once it is released');
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-26');

it('PRB-26 a row-lock waiter shows in INNODB_TRX as LOCK WAIT (needs PROCESS)', function (string $engine): void {
    $holder = ProbeTargets::connect($engine);
    $observer = ProbeTargets::connect($engine, 'b');
    ProbeTargets::table($holder, $engine, 'probe_prb26', 'id INT PRIMARY KEY');
    $holder->insert('INSERT INTO probe_prb26 (id) VALUES (1)');

    $grants = array_map(fn ($row) => array_values((array) $row)[0], $observer->select('SHOW GRANTS'));

    $holder->beginTransaction();
    $holder->select('select id from `probe_prb26` where id = 1 for update');

    $child = prb26Child($holder, [
        'SET SESSION innodb_lock_wait_timeout = 20',
        'START TRANSACTION',
        'select id from `probe_prb26` where id = 1 for update',
        'ROLLBACK',
    ]);

    try {
        // RaceLocks::waitsForRowLock()
        $byId = ProbeReport::attempt(fn () => prb26Poll(fn () => (int) $observer->scalar(
            "select count(*) from information_schema.INNODB_TRX where trx_state = 'LOCK WAIT' and trx_mysql_thread_id = ?",
            [$child['id']]
        )));
        // RaceLocks::waitingForUpdate()
        $byQuery = ProbeReport::attempt(fn () => (int) $observer->scalar(
            "select count(*) from information_schema.INNODB_TRX where trx_state = 'LOCK WAIT'
               and trx_mysql_thread_id <> CONNECTION_ID() and trx_query like ?",
            ['%from `probe_prb26`%for update%']
        ));
    } finally {
        $holder->rollBack();
        $output = prb26Finish($child);
    }

    $observed = [
        'observer_grants' => $grants,
        'child_connection_id' => $child['id'],
        'waits_for_row_lock' => $byId,
        'waiting_for_update' => $byQuery,
        'child_output' => $output,
    ];
    ProbeReport::observe('PRB-26', $engine, 'row_lock', $observed);

    // toContain() takes needles only (a message would be read as a second needle; run 173).
    expect(str_contains(implode(' ', $grants), 'GRANT PROCESS ON *.*'))->toBe(true, 'the CI job must grant PROCESS to the test user')
        ->and($byId)->toBe(['ok' => 1])
        ->and($byQuery)->toBe(['ok' => 1])
        ->and((int) ($output[2][0][0] ?? 0))->toBe(1, 'the child gets the row once the holder rolls back');
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-26');
