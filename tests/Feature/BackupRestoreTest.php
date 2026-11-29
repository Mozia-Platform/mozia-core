<?php

use App\Casts\EncryptedPluginConfig;
use App\Models\AppPlugin;
use App\Models\User;
use App\Support\Backup\BackupManifest;
use App\Support\Backup\MaintenanceWindow;
use App\Support\Backup\Tools\BackupToolUnavailable;
use App\Support\Backup\Tools\DatabaseDumpTool;
use App\Support\Backup\Tools\DumpTools;
use App\Support\Database\Dialect\DialectResolver;
use App\Support\Database\Dialect\Engine;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Modules\Apps\app\Models\App;

/**
 * REL-08: the parts of backup and restore that decide whether anything happens at all.
 * The end-to-end rehearsal (the engine's dump client, two databases, HTTP checks) is a
 * script in the release evidence (G8): it needs committed data and a second database, which
 * RefreshDatabase cannot provide. These run on every engine; a backup here records the
 * engine under test.
 */
function brDir(): string
{
    $dir = sys_get_temp_dir().'/mozia-br-'.bin2hex(random_bytes(4));
    mkdir($dir, 0700, true);

    return $dir;
}

/** A minimal, internally consistent backup directory (the dump is a placeholder). */
function brBackup(array $override = []): string
{
    $dir = brDir();
    file_put_contents("{$dir}/database.dump", 'PGDMP placeholder');
    file_put_contents("{$dir}/files.sha256", '');
    $manifest = array_replace([
        'format' => BackupManifest::FORMAT,
        'complete' => true,
        'incomplete_reason' => null,
        'created_at' => '2026-11-09T00:00:00+00:00',
        'consistency' => 'maintenance-mode',
        'migrations' => BackupManifest::codeMigrations(),
        'database' => ['engine' => brEngine()->value],
        'app_key' => ['fingerprint' => BackupManifest::currentFingerprint(), 'cipher' => 'AES-256-CBC', 'previous_keys' => 0],
        'files' => ['rows' => 0, 'objects' => 0, 'missing' => 0, 'bytes' => 0, 'disks' => [], 'object_storage' => 'included'],
        'artifacts' => [
            'database.dump' => BackupManifest::describe("{$dir}/database.dump"),
            'files.sha256' => BackupManifest::describe("{$dir}/files.sha256"),
        ],
    ], $override);
    BackupManifest::write($dir, $manifest);

    return $dir;
}

function brEngine(): Engine
{
    return app(DialectResolver::class)->for()->engine();
}

/**
 * Replace the dump tools with the real one for each engine, except where $override says.
 * By default only the archive read is stubbed (the placeholder dump is not a real one), so
 * the checks after it are what a test exercises.
 *
 * @param  array<string, Closure>  $override  method => replacement
 */
function brTools(array $override = []): void
{
    $override += ['verifyArchive' => fn (): int => 0];

    app()->bind(DumpTools::class, fn () => new class($override) extends DumpTools
    {
        public function __construct(private array $override) {}

        public function for(Engine $engine, ?\Illuminate\Database\Connection $connection = null): DatabaseDumpTool
        {
            return new class(parent::for($engine, $connection), $this->override) implements DatabaseDumpTool
            {
                public function __construct(private DatabaseDumpTool $tool, private array $override) {}

                public function __call(string $method, array $arguments): mixed
                {
                    return isset($this->override[$method]) ? ($this->override[$method])(...$arguments) : $this->tool->{$method}(...$arguments);
                }

                public function engine(): Engine
                {
                    return $this->__call('engine', []);
                }

                public function name(): string
                {
                    return $this->__call('name', []);
                }

                public function ensureUsable(): void
                {
                    $this->__call('ensureUsable', []);
                }

                public function describe(): string
                {
                    return $this->__call('describe', []);
                }

                public function supportsOnline(): bool
                {
                    return $this->__call('supportsOnline', []);
                }

                public function capture(string $file, Closure $read): mixed
                {
                    return $this->__call('capture', [$file, $read]);
                }

                public function serverVersion(): string
                {
                    return $this->__call('serverVersion', []);
                }

                public function manifest(string $serverVersion): array
                {
                    return $this->__call('manifest', [$serverVersion]);
                }

                public function verifyArchive(string $file): int
                {
                    return $this->__call('verifyArchive', [$file]);
                }

                public function targetTables(): array
                {
                    return $this->__call('targetTables', []);
                }

                public function ensureRestorable(array $manifest): void
                {
                    $this->__call('ensureRestorable', [$manifest]);
                }

                public function restore(string $file): void
                {
                    $this->__call('restore', [$file]);
                }

                public function verifyRestored(array $manifest): void
                {
                    $this->__call('verifyRestored', [$manifest]);
                }

                public function restoresAtomically(): bool
                {
                    return $this->__call('restoresAtomically', []);
                }
            };
        }
    });
}

afterEach(function (): void {
    foreach (File::glob(sys_get_temp_dir().'/mozia-br-*') as $dir) {
        File::deleteDirectory($dir);
    }

    // A successful restore records itself in storage/; do not leave the test's record behind.
    File::delete(storage_path('mozia-restore.json'));
});

// --- the APP_KEY fingerprint ------------------------------------------------------------

test('the key fingerprint is stable, distinguishes keys, and does not contain the key', function (): void {
    $key = 'base64:'.base64_encode(random_bytes(32));
    $other = 'base64:'.base64_encode(random_bytes(32));
    $fingerprint = BackupManifest::fingerprint($key);

    expect($fingerprint)->toBe(BackupManifest::fingerprint($key))
        ->and($fingerprint)->not->toBe(BackupManifest::fingerprint($other))
        ->and($fingerprint)->toStartWith('sha256:')
        ->and(str_contains($fingerprint, substr($key, 7, 12)))->toBeFalse('fingerprint leaks key material')
        // Domain-separated: not the plain hash of the key bytes.
        ->and(str_contains(hash('sha256', base64_decode(substr($key, 7))), substr($fingerprint, 7)))->toBeFalse();
});

test('a backup records the fingerprint and never the key or other credentials', function (): void {
    $manifest = file_get_contents(brBackup().'/manifest.json');

    expect(str_contains($manifest, substr((string) config('app.key'), 7, 16)))->toBeFalse('APP_KEY in manifest')
        ->and(str_contains($manifest, (string) config('database.connections.pgsql.password')))->toBeFalse('DB password in manifest')
        ->and($manifest)->toContain(BackupManifest::currentFingerprint());
});

// --- verifying a backup -----------------------------------------------------------------

test('a consistent backup verifies', function (): void {
    expect(BackupManifest::verify(brBackup())['format'])->toBe(BackupManifest::FORMAT);
});

test('verification refuses broken backups with a precise reason', function (callable $break, string $reason): void {
    $dir = brBackup();
    $break($dir);

    expect(fn () => BackupManifest::verify($dir))->toThrow(RuntimeException::class, $reason);
})->with([
    'missing directory' => [fn (string $d) => File::deleteDirectory($d), 'Backup directory not found'],
    'missing manifest' => [fn (string $d) => unlink("{$d}/manifest.json"), 'manifest.json is missing'],
    'unreadable manifest' => [fn (string $d) => file_put_contents("{$d}/manifest.json", '{nope'), 'Unreadable or unsupported manifest'],
    'missing artifact' => [fn (string $d) => unlink("{$d}/database.dump"), 'Artifact database.dump is missing'],
    // Same length as the original, so only the checksum can tell.
    'corrupted artifact' => [fn (string $d) => file_put_contents("{$d}/database.dump", 'PGDMP placeholdeX'), 'does not match its checksum'],
    'marked incomplete' => [function (string $d): void {
        $m = json_decode(file_get_contents("{$d}/manifest.json"), true);
        $m['complete'] = false;
        $m['incomplete_reason'] = '1 file row(s) reference an object that is not on disk.';
        file_put_contents("{$d}/manifest.json", json_encode($m));
    }, 'marked incomplete'],
    'partial: no file list' => [function (string $d): void {
        $m = json_decode(file_get_contents("{$d}/manifest.json"), true);
        unset($m['artifacts']['files.sha256']);
        file_put_contents("{$d}/manifest.json", json_encode($m));
    }, 'does not list files.sha256'],
]);

test('a schema newer than the code is detected; an older one only needs migrate', function (): void {
    $code = BackupManifest::codeMigrations();

    expect(BackupManifest::unknownMigrations([...$code, '2099_01_01_000000_future']))->toBe(['2099_01_01_000000_future'])
        ->and(BackupManifest::unknownMigrations($code))->toBe([])
        ->and(BackupManifest::pendingMigrations(array_slice($code, 0, -1)))->toBe([end($code)])
        // The code's list is the migrations table's list on a fresh install.
        ->and(DB::table('migrations')->pluck('migration')->sort()->values()->all())->toBe(collect($code)->sort()->values()->all());
});

// --- refusals before anything is written ------------------------------------------------

test('backup requires maintenance mode unless --online is given', function (): void {
    $this->artisan('mozia:backup', ['destination' => brDir()])
        ->expectsOutputToContain('Run `php artisan down` first')
        ->assertExitCode(1);
});

test('backup refuses to leave files on remote storage silently out of the backup', function (): void {
    config(['filesystems.disks.s3.driver' => 's3']);
    $app = App::factory()->create(['owner_id' => User::factory()->create(['email' => 'o@mozia-br.io'])->id]);
    DB::table('files')->insert(['app_id' => $app->id, 'filename' => 'x', 'path' => 'x', 'mime_type' => 'x', 'size' => 1, 'disk' => 's3', 'created_at' => now(), 'updated_at' => now()]);

    // --online is PostgreSQL only (refused first on MySQL and MariaDB), so those engines
    // reach the storage check in maintenance mode.
    $mySqlFamily = brEngine()->isMySqlFamily();

    if ($mySqlFamily) {
        $this->artisan('down');
    }

    try {
        $this->artisan('mozia:backup', ['destination' => brDir(), ...($mySqlFamily ? [] : ['--online' => true])])
            ->expectsOutputToContain('A database backup without its files is incomplete')
            ->assertExitCode(1);
    } finally {
        if ($mySqlFamily) {
            $this->artisan('up');
        }
    }
});

test('restore refuses a backup encrypted under another key, or with no key', function (): void {
    $dir = brBackup(['app_key' => ['fingerprint' => BackupManifest::fingerprint('base64:'.base64_encode(random_bytes(32))), 'cipher' => 'AES-256-CBC', 'previous_keys' => 0]]);
    // The archive read runs first; stub it out so the key check is what is exercised.
    brTools();

    $this->artisan('mozia:restore', ['backup' => $dir, '--yes' => true])
        ->expectsOutputToContain('APP_KEY does not match the backup')
        ->assertExitCode(1);

    config(['app.key' => '']);
    $this->artisan('mozia:restore', ['backup' => brBackup(['app_key' => ['fingerprint' => 'sha256:x', 'cipher' => 'AES-256-CBC', 'previous_keys' => 0]]), '--yes' => true])
        ->expectsOutputToContain('APP_KEY is not set')
        ->assertExitCode(1);
});

test('restore refuses a target database that already has tables', function (): void {
    brTools();

    $this->artisan('mozia:restore', ['backup' => brBackup(), '--yes' => true])
        ->expectsOutputToContain('The target database is not empty')
        ->assertExitCode(1);

    expect(DB::table('migrations')->count())->toBe(count(BackupManifest::codeMigrations()));
});

// --- engines and client tools (Stage 2 DB-12) -------------------------------------------

test('a backup made before 1.2.0 is a PostgreSQL backup', function (): void {
    expect(BackupManifest::engine(['database' => ['driver' => 'pgsql', 'server_version' => '16.4']]))->toBe('pgsql')
        ->and(BackupManifest::engine(['database' => ['driver' => 'mysql', 'engine' => 'mariadb']]))->toBe('mariadb')
        ->and(BackupManifest::engine([]))->toBe('pgsql');
});

test('restore refuses a backup taken on another engine, before anything is written', function (): void {
    brTools();
    $other = brEngine() === Engine::Postgres ? Engine::MariaDb : Engine::Postgres;

    $this->artisan('mozia:restore', ['backup' => brBackup(['database' => ['engine' => $other->value]]), '--yes' => true])
        ->expectsOutputToContain("The target database must be {$other->label()}")
        ->assertExitCode(1);
});

test('backup refuses --online where the dump cannot share the file list snapshot', function (): void {
    brTools(['supportsOnline' => fn (): bool => false, 'name' => fn (): string => 'mariadb-dump']);
    $destination = brDir();

    $this->artisan('mozia:backup', ['destination' => $destination, '--online' => true])
        ->expectsOutputToContain('--online is available on PostgreSQL only')
        ->assertExitCode(1);

    expect(File::glob("{$destination}/mozia-backup-*"))->toBe([]);
});

test('backup refuses clearly when no compatible client is present, and writes nothing', function (): void {
    brTools([
        'supportsOnline' => fn (): bool => true,
        'ensureUsable' => fn () => throw new BackupToolUnavailable('No mysqldump and mysql on PATH.'),
    ]);
    $destination = brDir();

    $this->artisan('mozia:backup', ['destination' => $destination, '--online' => true])
        ->expectsOutputToContain('No mysqldump and mysql on PATH. Nothing was written.')
        ->assertExitCode(1);

    expect(File::glob("{$destination}/mozia-backup-*"))->toBe([]);
});

// --- MySQL 8.4 from a host or sidecar (owner decision on Q7) ------------------------------

/**
 * A dump of the database under test as the engine's own client writes it: a header naming
 * this database and server, `apps` and the maintenance-window table with their data
 * sections, the window's row when $token is given, and the completion trailer.
 */
function brDump(string $completedAt, ?string $token = null, bool $windowTable = true): string
{
    $server = (string) DB::selectOne('select version() as v')->v;
    preg_match('/^\d+\.\d+\.\d+/', $server, $m);
    $header = brEngine() === Engine::MySql
        ? "-- MySQL dump 10.13  Distrib {$m[0]}, for Linux (x86_64)"
        : "-- MariaDB dump 10.19-{$m[0]}-MariaDB, for Linux (x86_64)";
    $file = brDir().'/sidecar.sql';
    file_put_contents($file, "{$header}\n--\n-- Host: 127.0.0.1    Database: ".DB::connection()->getConfig('database')."\n-- ------------------------------------------------------\n-- Server version\t{$server}\n\n"
        ."CREATE TABLE `apps` (\n  `id` bigint\n);\n\n--\n-- Dumping data for table `apps`\n--\n\n"
        .($windowTable ? "CREATE TABLE `maintenance_windows` (\n  `id` bigint unsigned NOT NULL AUTO_INCREMENT,\n  `token` char(64) NOT NULL,\n  `started_at` datetime NOT NULL,\n  `ended_at` datetime DEFAULT NULL\n);\n\n--\n-- Dumping data for table `maintenance_windows`\n--\n\n" : '')
        .($windowTable && $token !== null ? "INSERT INTO `maintenance_windows` VALUES (1,'{$token}','{$completedAt}',NULL);\n" : '')
        ."\n-- Dump completed on {$completedAt}\n");

    return $file;
}

test('php artisan down opens a window with a fresh token on MySQL and MariaDB, and up ends it', function (): void {
    $windows = fn () => DB::table('maintenance_windows')->orderBy('id')->get(['token', 'ended_at']);

    if (! brEngine()->isMySqlFamily()) {
        // PostgreSQL's down and up do no database I/O at all (ARCH_REVIEW_WAVE2 §19).
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->artisan('down');
        $this->artisan('up');

        expect($queries)->toBe([])
            ->and($windows())->toHaveCount(0);

        return;
    }

    $this->artisan('down');
    $first = $windows();
    $this->artisan('up');
    $afterUp = $windows();
    $this->artisan('down');
    $second = $windows();
    $this->artisan('up');

    expect($first)->toHaveCount(1)
        ->and($first[0]->token)->toMatch('/^[0-9a-f]{64}$/')
        ->and($first[0]->ended_at)->toBeNull()
        ->and($afterUp[0]->ended_at)->not->toBeNull()
        ->and($second)->toHaveCount(2)
        ->and($second[1]->token)->toMatch('/^[0-9a-f]{64}$/')
        ->and($second[1]->token)->not->toBe($first[0]->token)
        ->and($second[1]->ended_at)->toBeNull()
        ->and($windows()->whereNull('ended_at'))->toHaveCount(0);
});

test('a dump made outside is taken in on MySQL and MariaDB only, and only if its data holds this window\'s token', function (): void {
    $this->artisan('down');

    try {
        if (! brEngine()->isMySqlFamily()) {
            $this->artisan('mozia:backup', ['destination' => brDir(), '--database-dump' => brDir().'/any.sql'])
                ->expectsOutputToContain('--database-dump is for MySQL and MariaDB')
                ->assertExitCode(1);

            return;
        }

        $token = MaintenanceWindow::current()['token'] ?? null;
        $now = now()->utc();
        $destination = brDir();
        expect($token)->not->toBeNull();

        // The table left out of the dump (--ignore-table): no proof either way.
        $this->artisan('mozia:backup', ['destination' => $destination, '--database-dump' => brDump($now->format('Y-m-d H:i:s'), $token, windowTable: false)])
            ->expectsOutputToContain('does not include the maintenance_windows table')
            ->assertExitCode(1);

        // No row with a token: the dump's snapshot predates `down` (whatever its time says).
        $this->artisan('mozia:backup', ['destination' => $destination, '--database-dump' => brDump($now->format('Y-m-d H:i:s'))])
            ->expectsOutputToContain('was not made inside this maintenance window: its maintenance_windows rows hold no window token')
            ->assertExitCode(1);

        // Another window's token is no better.
        $this->artisan('mozia:backup', ['destination' => $destination, '--database-dump' => brDump($now->format('Y-m-d H:i:s'), str_repeat('0', 64))])
            ->expectsOutputToContain("hold only other windows' tokens")
            ->assertExitCode(1);

        // The token, but a completion time ahead of this clock (A-17-1, secondary).
        $this->artisan('mozia:backup', ['destination' => $destination, '--database-dump' => brDump($now->copy()->addHour()->format('Y-m-d H:i:s'), $token)])
            ->expectsOutputToContain('run the dump client with TZ=UTC')
            ->assertExitCode(1);

        // The token and an in-window time: the window checks pass, and the dump is then
        // refused only because it does not hold this whole database.
        $this->artisan('mozia:backup', ['destination' => $destination, '--database-dump' => brDump($now->format('Y-m-d H:i:s'), $token)])
            ->expectsOutputToContain('does not hold this database as it is now')
            ->doesntExpectOutputToContain('maintenance window')
            ->assertExitCode(1);

        expect(File::glob("{$destination}/mozia-backup-*"))->toBe([]);
    } finally {
        $this->artisan('up');
    }
});

test('a dump made outside is refused when there is no current window token', function (): void {
    $this->artisan('down');
    MaintenanceWindow::close();

    try {
        $expected = brEngine()->isMySqlFamily()
            ? 'There is no current maintenance window token'
            : '--database-dump is for MySQL and MariaDB';

        // On PostgreSQL the option is refused before the file is read.
        $dump = brEngine()->isMySqlFamily() ? brDump(now()->utc()->format('Y-m-d H:i:s')) : brDir().'/any.sql';

        $this->artisan('mozia:backup', ['destination' => brDir(), '--database-dump' => $dump])
            ->expectsOutputToContain($expected)
            ->assertExitCode(1);
    } finally {
        $this->artisan('up');
    }
});

test('a database restored outside is accepted only when it holds the backup', function (): void {
    brTools();

    if (! brEngine()->isMySqlFamily()) {
        $this->artisan('mozia:restore', ['backup' => brBackup(), '--yes' => true, '--database-restored-externally' => true])
            ->expectsOutputToContain('--database-restored-externally is for MySQL and MariaDB')
            ->assertExitCode(1);

        return;
    }

    // The test database is migrated and has no files: it "holds" a backup of the same
    // schema with no file rows, and not one with five.
    $this->artisan('mozia:restore', ['backup' => brBackup(['files' => ['rows' => 5, 'objects' => 0, 'missing' => 0, 'bytes' => 0, 'disks' => [], 'object_storage' => 'included']]), '--yes' => true, '--database-restored-externally' => true])
        ->expectsOutputToContain('This database does not hold this backup: 0 file row(s) here, 5 in the backup')
        ->assertExitCode(1);

    // R-19-1 (ARCH_REVIEW_WAVE2 §20): a backup taken during a window carries that open
    // window. The restore closes it -- rows kept, so the counts still match -- and external
    // dumps are refused until a new `down` opens a window of this installation.
    $this->artisan('down');

    try {
        $sourceToken = str_repeat('ab', 32);
        DB::table('maintenance_windows')->insert(['token' => $sourceToken, 'started_at' => now()->utc(), 'ended_at' => null]);
        $rows = DB::table('maintenance_windows')->count();

        $this->artisan('mozia:restore', ['backup' => brBackup(), '--yes' => true, '--database-restored-externally' => true])
            ->expectsOutputToContain('Restore complete and verified.')
            ->expectsOutputToContain('refused until you run `php artisan up`, then `php artisan down`')
            ->assertExitCode(0);

        expect(DB::table('maintenance_windows')->whereNull('ended_at')->count())->toBe(0)
            ->and(DB::table('maintenance_windows')->count())->toBe($rows)
            ->and(MaintenanceWindow::current())->toBeNull();

        // The real dump tools again: --database-dump needs a MySqlFamilyDumpTool, which the
        // brTools() stand-in for the restore above is not.
        app()->offsetUnset(DumpTools::class);

        $this->artisan('mozia:backup', ['destination' => brDir(), '--database-dump' => brDump(now()->utc()->format('Y-m-d H:i:s'), $sourceToken)])
            ->expectsOutputToContain('There is no current maintenance window token')
            ->assertExitCode(1);

        $this->artisan('up');
        $this->artisan('down');

        expect(MaintenanceWindow::current())->not->toBeNull()
            ->and(MaintenanceWindow::current()['token'])->not->toBe($sourceToken);
    } finally {
        $this->artisan('up');
    }
});

// --- the deployment check sees a wrong key ----------------------------------------------

test('the deployment check fails when stored secrets do not decrypt with this key', function (): void {
    $state = function (): array {
        Artisan::call('mozia:deployment-check', ['--json' => true]);
        $raw = Artisan::output();
        $checks = array_column(json_decode(substr($raw, 0, strpos($raw, "\n]") + 2), true), null, 'capability');

        return [$checks['encryption']['state'], $checks['encryption']['detail']];
    };

    expect($state()[1])->toBe('No encrypted data stored yet.');

    $app = App::factory()->create(['owner_id' => User::factory()->create(['email' => 'o@mozia-br.io'])->id]);
    AppPlugin::query()->create(['app_id' => $app->id, 'plugin_id' => 'rate-limit', 'enabled' => true, 'config' => ['secret' => 'value']]);
    expect($state())->toBe(['OK', '1 sampled encrypted value(s) decrypt with this APP_KEY.']);

    // The same row, as it would look under another installation's key.
    $foreign = new Encrypter(random_bytes(32), 'AES-256-CBC');
    DB::table('app_plugins')->where('app_id', $app->id)->update([
        'config' => json_encode([EncryptedPluginConfig::ENVELOPE_KEY => $foreign->encryptString('{"secret":"value"}')]),
    ]);
    [$stateNow, $detail] = $state();

    expect($stateNow)->toBe('FAIL')
        ->and($detail)->toContain('1 of 1 sampled');
});
