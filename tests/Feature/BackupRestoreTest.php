<?php

use App\Casts\EncryptedPluginConfig;
use App\Models\AppPlugin;
use App\Models\User;
use App\Support\Backup\BackupManifest;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Modules\Apps\app\Models\App;

/**
 * REL-08: the parts of backup and restore that decide whether anything happens at all.
 * The end-to-end rehearsal (pg_dump, pg_restore, two databases, HTTP checks) is a script
 * in the release evidence: it needs committed data and a second database, which
 * RefreshDatabase cannot provide.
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

    $this->artisan('mozia:backup', ['destination' => brDir(), '--online' => true])
        ->expectsOutputToContain('A database backup without its files is incomplete')
        ->assertExitCode(1);
});

test('restore refuses a backup encrypted under another key, or with no key', function (): void {
    $dir = brBackup(['app_key' => ['fingerprint' => BackupManifest::fingerprint('base64:'.base64_encode(random_bytes(32))), 'cipher' => 'AES-256-CBC', 'previous_keys' => 0]]);
    // pg_restore --list runs first; stub it out so the key check is what is exercised.
    $this->app->bind(\App\Console\Commands\RestoreCommand::class, fn () => new class extends \App\Console\Commands\RestoreCommand
    {
        protected function tool(array $command, string $tool): string
        {
            return '';
        }
    });

    $this->artisan('mozia:restore', ['backup' => $dir, '--yes' => true])
        ->expectsOutputToContain('APP_KEY does not match the backup')
        ->assertExitCode(1);

    config(['app.key' => '']);
    $this->artisan('mozia:restore', ['backup' => brBackup(['app_key' => ['fingerprint' => 'sha256:x', 'cipher' => 'AES-256-CBC', 'previous_keys' => 0]]), '--yes' => true])
        ->expectsOutputToContain('APP_KEY is not set')
        ->assertExitCode(1);
});

test('restore refuses a target database that already has tables', function (): void {
    $this->app->bind(\App\Console\Commands\RestoreCommand::class, fn () => new class extends \App\Console\Commands\RestoreCommand
    {
        protected function tool(array $command, string $tool): string
        {
            return '';
        }
    });

    $this->artisan('mozia:restore', ['backup' => brBackup(), '--yes' => true])
        ->expectsOutputToContain('The target database is not empty')
        ->assertExitCode(1);

    expect(DB::table('migrations')->count())->toBe(count(BackupManifest::codeMigrations()));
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
