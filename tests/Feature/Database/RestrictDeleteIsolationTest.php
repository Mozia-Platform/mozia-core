<?php

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\RaceLocks;

/*
|--------------------------------------------------------------------------
| P5 (Core 1.2.0, DB-9) -- a reference committed while a restricted delete waits is seen
|--------------------------------------------------------------------------
|
| A2: a delete locks its target FOR UPDATE and only then looks for references; a write
| through a ruled relation locks the target FOR SHARE. When the writer is first, the
| delete waits for it, and its reference query -- a new statement -- must see the
| reference the writer committed meanwhile. That holds under READ COMMITTED, which
| PostgreSQL uses by default and Core sets on its MySQL and MariaDB connections (DB-3).
| Under InnoDB's default REPEATABLE READ the query would read the snapshot taken by the
| delete's first read, before the wait, and let the delete through (PRB-08 shows that).
|
| Two real connections, in two processes (tests/Fixtures/restrict-delete-*.php):
| 1. the writer locks the customer FOR SHARE, inserts an order naming it, and holds;
| 2. the delete starts, and is seen waiting for the customer's row lock;
| 3. the writer commits; the delete must then refuse (409's exception), and the
|    customer must still be there.
| The fixtures are written through a second connection that commits, since the test's
| own connection sits inside RefreshDatabase's transaction, which the children cannot see.
*/

/** @return array{connection: Connection, user: int, app: int, customers: int, orders: int, customer: int} */
function rdiFixture(): array
{
    config()->set('database.connections.restrict_iso', config('database.connections.'.config('database.default')));
    $db = DB::connection('restrict_iso');
    $tag = 'rdi-'.Str::lower(Str::random(8));
    $now = now();

    $user = $db->table('users')->insertGetId([
        'name' => 'Restrict', 'email' => "{$tag}@example.com", 'password' => Hash::make('restrict-password-1'),
        'created_at' => $now, 'updated_at' => $now,
    ]);
    $app = $db->table('apps')->insertGetId([
        'name' => $tag, 'slug' => $tag, 'owner_id' => $user, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $customers = $db->table('collections')->insertGetId([
        'app_id' => $app, 'name' => 'customers', 'schema' => null, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $orders = $db->table('collections')->insertGetId([
        'app_id' => $app,
        'name' => 'orders',
        // A rule stored before 1.1.2, enforced as restrict (A2).
        'schema' => json_encode(['fields' => [
            ['name' => 'title', 'type' => 'string'],
            ['name' => 'customer', 'type' => 'relation', 'target_collection' => 'customers', 'mode' => 'one', 'on_delete' => 'restrict'],
        ]]),
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $customer = $db->table('records')->insertGetId([
        'app_id' => $app, 'collection_id' => $customers, 'data' => json_encode(['name' => 'Ada']),
        'created_at' => $now, 'updated_at' => $now,
    ]);

    return ['connection' => $db, 'user' => $user, 'app' => $app, 'customers' => $customers, 'orders' => $orders, 'customer' => $customer];
}

/** @param  list<string>  $arguments */
function rdiSpawn(string $script, array $arguments): Process
{
    $db = config('database.connections.'.config('database.default'));

    $process = new Process([PHP_BINARY, base_path("tests/Fixtures/{$script}"), ...$arguments], base_path(), [
        'APP_ENV' => 'testing',
        'APP_KEY' => config('app.key'),
        'DB_CONNECTION' => config('database.default'),
        'DB_URL' => (string) ($db['url'] ?? ''),
        'DB_HOST' => (string) $db['host'],
        'DB_PORT' => (string) $db['port'],
        'DB_DATABASE' => (string) $db['database'],
        'DB_USERNAME' => (string) $db['username'],
        'DB_PASSWORD' => (string) $db['password'],
        'CACHE_STORE' => 'array',
        'SESSION_DRIVER' => 'array',
        'QUEUE_CONNECTION' => 'sync',
        'BROADCAST_CONNECTION' => 'null',
    ], null, 120);

    $process->start();

    return $process;
}

/** Wait until $name's session is in $state, failing if a child dies first. */
function rdiWaitFor(Connection $observer, string $name, Process $process, string $state, array $keys, array $all, int $seconds = 60): void
{
    $deadline = microtime(true) + $seconds;

    while (RaceLocks::state($observer, $name, $process->getErrorOutput(), $keys) !== $state) {
        foreach ($all as $child) {
            if (! $child->isRunning()) {
                throw new RuntimeException("a child ended before {$name} reached {$state}: "
                    .Str::limit($child->getErrorOutput().$child->getOutput(), 2000));
            }
        }

        if (microtime(true) > $deadline) {
            throw new RuntimeException("timed out waiting for {$name} to reach {$state}");
        }

        usleep(25_000);
    }
}

/** @return array<string, mixed> */
function rdiResult(Process $process): array
{
    $process->wait();
    $result = json_decode($process->getOutput(), true);

    if (! is_array($result)) {
        throw new RuntimeException("child failed (exit {$process->getExitCode()}): ".Str::limit($process->getErrorOutput().$process->getOutput(), 3000));
    }

    return $result;
}

afterEach(function (): void {
    if (! isset($this->rdi)) {
        return;
    }

    foreach ($this->rdiProcesses ?? [] as $process) {
        $process->stop(5);
    }

    $db = $this->rdi['connection'];
    RaceLocks::releaseAll($db);
    // Collections and records go with the app (ON DELETE CASCADE).
    $db->table('apps')->where('id', $this->rdi['app'])->delete();
    $db->table('users')->where('id', $this->rdi['user'])->delete();
    $db->disconnect();
});

test('a reference committed while the delete waits for its lock refuses the delete', function (string $mode): void {
    $this->rdi = $f = rdiFixture();
    $db = $f['connection'];
    $barrier = random_int(1_000_000, 2_000_000_000);
    $writerName = "rdi-writer-{$barrier}";
    $deleterName = "rdi-deleter-{$barrier}";

    RaceLocks::hold($db, $barrier);

    $writer = rdiSpawn('restrict-delete-writer.php', [$writerName, (string) $barrier, (string) $f['app'], (string) $f['orders'], (string) $f['customer']]);
    $this->rdiProcesses = [$writer];

    // 1. The writer holds the customer FOR SHARE, with its reference inserted, uncommitted.
    rdiWaitFor($db, $writerName, $writer, "key:{$barrier}", [$barrier], [$writer]);

    // 2. The delete starts and queues on the customer's row lock.
    $deleter = rdiSpawn('restrict-delete-deleter.php', [$deleterName, $mode, (string) ($mode === 'record' ? $f['customer'] : $f['customers'])]);
    $this->rdiProcesses[] = $deleter;
    rdiWaitFor($db, $deleterName, $deleter, 'row', [$barrier], [$writer, $deleter]);

    // 3. The writer commits; the delete resumes.
    RaceLocks::release($db, $barrier);

    expect(rdiResult($writer)['committed'])->toBeTrue()
        ->and(rdiResult($deleter))->toBe(['outcome' => 'refused'])
        ->and($db->table('records')->where('id', $f['customer'])->whereNull('deleted_at')->exists())->toBeTrue()
        ->and($db->table('collections')->where('id', $f['customers'])->exists())->toBeTrue()
        ->and($db->table('records')->where('collection_id', $f['orders'])->count())->toBe(1);
})->with(['record', 'collection']);

test('without a concurrent reference the same delete goes through', function (string $mode): void {
    $this->rdi = $f = rdiFixture();
    $deleter = rdiSpawn('restrict-delete-deleter.php', ['rdi-alone-'.Str::random(6), $mode, (string) ($mode === 'record' ? $f['customer'] : $f['customers'])]);
    $this->rdiProcesses = [$deleter];

    expect(rdiResult($deleter))->toBe(['outcome' => 'deleted']);
})->with(['record', 'collection']);
