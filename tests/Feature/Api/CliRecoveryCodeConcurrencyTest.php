<?php

use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Fortify\RecoveryCode;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\Process\Process;

/*
 * A recovery code is spent exactly once even when several CLI logins present it at the
 * same moment. Each login runs in its own PHP process with its own PostgreSQL connection
 * (tests/Fixtures/cli-token-request.php), so the row lock is exercised for real.
 *
 * The test's own connection is inside RefreshDatabase's transaction, which the child
 * processes cannot see, so the account is written and removed through a second
 * connection ('cli_race') that commits.
 */

beforeEach(function () {
    if (DB::connection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Row-lock concurrency is qualified on PostgreSQL.');
    }

    config()->set('database.connections.cli_race', config('database.connections.'.config('database.default')));
    $this->race = DB::connection('cli_race');
    $this->email = 'race-'.Str::lower(Str::random(10)).'@example.com';
    $this->codes = [RecoveryCode::generate(), RecoveryCode::generate()];
    $this->userId = $this->race->table('users')->insertGetId([
        'name' => 'Race',
        'email' => $this->email,
        'password' => Hash::make('race-password-1'),
        'two_factor_secret' => encrypt(app(Google2FA::class)->generateSecretKey()),
        'two_factor_recovery_codes' => encrypt(json_encode($this->codes)),
        'two_factor_confirmed_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
});

afterEach(function () {
    if (! isset($this->race)) {
        return;
    }

    while ($this->race->transactionLevel() > 0) {
        $this->race->rollBack();
    }

    $this->race->table('personal_access_tokens')
        ->where('tokenable_type', User::class)->where('tokenable_id', $this->userId)->delete();
    $this->race->table('users')->where('id', $this->userId)->delete();
    $this->race->disconnect();
});

function startCliTokenProcess(string $email, string $recoveryCode, int $barrier): Process
{
    $db = config('database.connections.'.config('database.default'));

    $process = new Process([PHP_BINARY, base_path('tests/Fixtures/cli-token-request.php'), (string) $barrier], base_path(), [
        'APP_ENV' => 'testing',
        'APP_KEY' => config('app.key'),
        'DB_CONNECTION' => config('database.default'),
        'DB_URL' => (string) ($db['url'] ?? ''),
        'DB_HOST' => (string) $db['host'],
        'DB_PORT' => (string) $db['port'],
        'DB_DATABASE' => (string) $db['database'],
        'DB_USERNAME' => (string) $db['username'],
        'DB_PASSWORD' => (string) $db['password'],
        // The same cost as the stored hash, so no login rehashes (and writes) the password.
        'BCRYPT_ROUNDS' => (string) config('hashing.bcrypt.rounds'),
        'CACHE_STORE' => 'array',
        'SESSION_DRIVER' => 'array',
        'QUEUE_CONNECTION' => 'sync',
        'BROADCAST_CONNECTION' => 'null',
    ], json_encode(['email' => $email, 'password' => 'race-password-1', 'recovery_code' => $recoveryCode]), 120);

    $process->start();

    return $process;
}

/** @return array{status: int, body: array<string, mixed>} */
function cliTokenProcessResult(Process $process): array
{
    $process->wait();
    $result = json_decode($process->getOutput(), true);

    expect($result)->toBeArray("child process failed (exit {$process->getExitCode()}): ".Str::limit($process->getErrorOutput(), 2000));

    return $result;
}

/** @param  list<Process>  $processes  must all still be running while we wait */
function waitUntil(callable $condition, string $what, array $processes, int $seconds = 90): void
{
    $deadline = microtime(true) + $seconds;

    while (! $condition()) {
        foreach ($processes as $process) {
            if (! $process->isRunning()) {
                throw new RuntimeException("A login process ended before {$what} (exit {$process->getExitCode()}): "
                    .Str::limit($process->getErrorOutput().$process->getOutput(), 2000));
            }
        }

        if (microtime(true) > $deadline) {
            throw new RuntimeException("Timed out waiting for {$what}.");
        }

        usleep(50_000);
    }
}

test('one recovery code presented by eight concurrent logins is accepted exactly once', function () {
    /** @var Connection $race */
    $race = $this->race;
    $barrier = random_int(1_000_000, 2_000_000_000);
    $race->select('select pg_advisory_lock(?)', [$barrier]);

    $processes = [];
    foreach (range(1, 8) as $i) {
        $processes[] = startCliTokenProcess($this->email, $this->codes[0], $barrier);
    }

    // Release them together only once every process has booted and is queued on the key.
    waitUntil(fn () => (int) $race->scalar(
        "select count(*) from pg_locks where locktype = 'advisory' and objid = ? and not granted",
        [$barrier],
    ) === 8, 'all eight logins reached the barrier', $processes);
    $race->select('select pg_advisory_unlock(?)', [$barrier]);

    $results = array_map(cliTokenProcessResult(...), $processes);
    $statuses = array_count_values(array_column($results, 'status'));

    ksort($statuses);
    expect($statuses)->toBe([200 => 1, 422 => 7]);

    foreach ($results as $result) {
        if ($result['status'] === 422) {
            expect($result['body']['errors'])->toHaveKey('recovery_code');
        }
    }

    $tokens = $race->table('personal_access_tokens')
        ->where('tokenable_type', User::class)->where('tokenable_id', $this->userId)->get();
    $codes = json_decode(decrypt($race->table('users')->where('id', $this->userId)->value('two_factor_recovery_codes')), true);

    expect($tokens)->toHaveCount(1)
        ->and($tokens->first()->name)->toBe('mozia-cli')
        ->and($tokens->first()->expires_at)->not->toBeNull()
        ->and($codes)->not->toContain($this->codes[0])
        ->toContain($this->codes[1])
        ->toHaveCount(2);
});

test('a login waiting on the account row reads the recovery codes only after the lock is granted', function () {
    /** @var Connection $race */
    $race = $this->race;

    // Hold the row the way a concurrent login does, then start a login for the same code.
    $race->beginTransaction();
    $race->select('select id from users where id = ? for update', [$this->userId]);

    $process = startCliTokenProcess($this->email, $this->codes[0], 0);

    // Inside a transaction pg_stat_activity is a snapshot taken on first read; clear it
    // on every poll or the wait can never be observed.
    waitUntil(fn () => $race->select('select pg_stat_clear_snapshot()') !== null && (int) $race->scalar(
        "select count(*) from pg_stat_activity where datname = current_database() and pid <> pg_backend_pid()
           and wait_event_type = 'Lock' and query ilike '%from \"users\"%for update%'",
    ) === 1, 'the login queued on the account row lock', [$process]);

    // While it waits, the holder spends the code and commits.
    $race->table('users')->where('id', $this->userId)->update([
        'two_factor_recovery_codes' => encrypt(json_encode([$this->codes[1], RecoveryCode::generate()])),
    ]);
    $race->commit();

    $result = cliTokenProcessResult($process);

    expect($result['status'])->toBe(422)
        ->and($result['body']['errors'])->toHaveKey('recovery_code')
        ->and($race->table('personal_access_tokens')
            ->where('tokenable_type', User::class)->where('tokenable_id', $this->userId)->count())->toBe(0);
});
