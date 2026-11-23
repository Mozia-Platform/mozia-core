<?php

namespace Tests\Support;

use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Real concurrent requests for the two-factor race tests, each in its own PHP process
 * with its own PostgreSQL connection (tests/Fixtures/two-factor-race-request.php).
 *
 * The interleaving is controlled, not left to the scheduler. Every contender waits on
 * its own start key, so the test decides who goes first. It then waits again on a shared
 * rendezvous key at the moment it is about to write (after it has read and checked the
 * state it will change). The test releases the rendezvous only when every contender
 * either waits there, waits on a row lock, or has finished. So if two requests can both
 * read the same recovery codes (or the same 2FA state) before either commits, they will:
 * the race is forced, not hoped for. With correct locking the second contender is
 * parked on the row lock and reads only after the first commits.
 *
 * The test's own connection sits inside RefreshDatabase's transaction, which the child
 * processes cannot see, so everything they need is written, and removed, through a
 * second connection that commits.
 */
final class TwoFactorRace
{
    public const PASSWORD = 'race-password-1';

    public readonly Connection $db;

    public readonly int $rendezvous;

    private readonly string $prefix;

    /** @var array<string, array{process: Process, start: int}> */
    private array $contenders = [];

    /** @var list<int> */
    private array $heldStarts = [];

    /** @var list<int> */
    private array $users = [];

    public function __construct()
    {
        config()->set('database.connections.two_factor_race', config('database.connections.'.config('database.default')));
        $this->db = DB::connection('two_factor_race');
        $this->prefix = 'lm04-'.Str::lower(Str::random(8));
        $this->rendezvous = random_int(1_000_000, 2_000_000_000);
        $this->db->select('select pg_advisory_lock(?)', [$this->rendezvous]);
    }

    /** A committed user; `$twoFactor` columns are stored as given (already encrypted). */
    public function createUser(array $twoFactor = []): int
    {
        $id = $this->db->table('users')->insertGetId([
            'name' => 'Race',
            'email' => $this->prefix.'-'.count($this->users).'@example.com',
            'password' => Hash::make(self::PASSWORD),
            'created_at' => now(),
            'updated_at' => now(),
            ...$twoFactor,
        ]);

        return $this->users[] = $id;
    }

    public function email(int $userId): string
    {
        return (string) $this->db->table('users')->where('id', $userId)->value('email');
    }

    public function user(int $userId): object
    {
        return $this->db->table('users')->where('id', $userId)->first();
    }

    /** @return list<string> the user's stored recovery codes, read from the committed row */
    public function recoveryCodes(int $userId): array
    {
        return json_decode(decrypt($this->db->table('users')->where('id', $userId)->value('two_factor_recovery_codes')), true);
    }

    public function cliTokenCount(int $userId, ?string $name = 'mozia-cli'): int
    {
        return $this->db->table('personal_access_tokens')
            ->where('tokenable_type', User::class)->where('tokenable_id', $userId)
            ->when($name !== null, fn ($query) => $query->where('name', $name))
            ->count();
    }

    /**
     * Start a contender, held at its start key until release().
     *
     * @param  'cli'|'web'|'confirm'|'api'  $mode
     * @param  'user'|'token'|'none'  $hook  where it pauses at the rendezvous
     * @param  string|null  $startWith  share another contender's start key (released together)
     */
    public function start(string $name, string $mode, array $input, string $hook = 'user', ?string $startWith = null): void
    {
        if ($startWith !== null) {
            $start = $this->contenders[$startWith]['start'];
        } else {
            $start = random_int(1_000_000, 2_000_000_000);
            $this->db->select('select pg_advisory_lock(?)', [$start]);
            $this->heldStarts[] = $start;
        }

        $this->contenders[$name] = [
            'process' => $this->spawn($mode, $this->prefix.'-'.$name, $start, $this->rendezvous, $hook, $input),
            'start' => $start,
        ];

        $this->waitFor([$name], ['start'], "{$name} to boot and wait at its start");
    }

    /** Let a contender (and any sharing its start key) send its request. */
    public function release(string $name): void
    {
        $start = $this->contenders[$name]['start'];
        $this->db->select('select pg_advisory_unlock(?)', [$start]);
        $this->heldStarts = array_values(array_diff($this->heldStarts, [$start]));
    }

    /**
     * Wait until every contender is parked (at the rendezvous or on a row lock) or done,
     * then let them all continue past the rendezvous.
     */
    /**
     * @return array<string, string> where each contender was parked when released:
     *                               rendezvous (about to write), row (waiting for the row lock) or exited
     */
    public function settleAndContinue(): array
    {
        $states = $this->waitFor(array_keys($this->contenders), ['rendezvous', 'row', 'exited'], 'every contender to park or finish');
        $this->db->select('select pg_advisory_unlock(?)', [$this->rendezvous]);

        return $states;
    }

    /**
     * One request run to completion with no barrier, e.g. a follow-up check.
     *
     * @param  'cli'|'web'|'confirm'|'api'  $mode
     * @return array<string, mixed>
     */
    public function run(string $mode, array $input): array
    {
        return $this->output($this->spawn($mode, $this->prefix.'-once', 0, 0, 'none', $input));
    }

    /** @return array<string, mixed> */
    public function result(string $name): array
    {
        return $this->output($this->contenders[$name]['process']);
    }

    /**
     * @param  list<string>  $names
     * @param  list<string>  $states
     * @return array<string, string> the state of each contender once all were in `$states`
     */
    public function waitFor(array $names, array $states, string $what, int $seconds = 90): array
    {
        $deadline = microtime(true) + $seconds;

        while (true) {
            $current = [];
            foreach ($names as $name) {
                $current[$name] = $this->state($name);
            }

            if (array_diff($current, $states) === []) {
                return $current;
            }

            foreach ($names as $name) {
                $process = $this->contenders[$name]['process'];
                if (! $process->isRunning() && ! in_array('exited', $states, true)) {
                    throw new RuntimeException("{$name} ended before {$what} (exit {$process->getExitCode()}): "
                        .Str::limit($process->getErrorOutput().$process->getOutput(), 2000));
                }
            }

            if (microtime(true) > $deadline) {
                throw new RuntimeException("Timed out waiting for {$what}: ".json_encode($current));
            }

            usleep(25_000);
        }
    }

    /** start | rendezvous | row | exited | running */
    public function state(string $name): string
    {
        ['process' => $process, 'start' => $start] = $this->contenders[$name];

        if (! $process->isRunning()) {
            return 'exited';
        }

        $row = $this->db->selectOne(
            "select a.wait_event_type, a.wait_event,
                    exists (select 1 from pg_locks l where l.pid = a.pid and l.locktype = 'advisory'
                            and not l.granted and l.objid = ?) as at_start,
                    exists (select 1 from pg_locks l where l.pid = a.pid and l.locktype = 'advisory'
                            and not l.granted and l.objid = ?) as at_rendezvous
               from pg_stat_activity a where a.application_name = ?",
            [$start, $this->rendezvous, $this->prefix.'-'.$name],
        );

        return match (true) {
            $row === null => 'running',
            (bool) $row->at_start => 'start',
            (bool) $row->at_rendezvous => 'rendezvous',
            $row->wait_event_type === 'Lock' && in_array($row->wait_event, ['transactionid', 'tuple'], true) => 'row',
            default => 'running',
        };
    }

    /** Stop every process, release every key and delete what the race created. */
    public function cleanUp(): void
    {
        foreach ($this->contenders as ['process' => $process]) {
            $process->stop(5);
        }

        while ($this->db->transactionLevel() > 0) {
            $this->db->rollBack();
        }

        $this->db->select('select pg_advisory_unlock_all()');

        if ($this->users !== []) {
            $this->db->table('personal_access_tokens')
                ->where('tokenable_type', User::class)->whereIn('tokenable_id', $this->users)->delete();
            $this->db->table('users')->whereIn('id', $this->users)->delete();
        }

        $this->db->disconnect();
    }

    private function spawn(string $mode, string $application, int $start, int $rendezvous, string $hook, array $input): Process
    {
        $db = config('database.connections.'.config('database.default'));

        $process = new Process(
            [PHP_BINARY, base_path('tests/Fixtures/two-factor-race-request.php'), $mode, $application, (string) $start, (string) $rendezvous, $hook],
            base_path(),
            [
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
            ],
            json_encode($input),
            120,
        );

        $process->start();

        return $process;
    }

    /** @return array<string, mixed> */
    private function output(Process $process): array
    {
        $process->wait();
        $result = json_decode($process->getOutput(), true);

        if (! is_array($result)) {
            throw new RuntimeException("Race process failed (exit {$process->getExitCode()}): ".Str::limit($process->getErrorOutput().$process->getOutput(), 3000));
        }

        return $result;
    }
}
