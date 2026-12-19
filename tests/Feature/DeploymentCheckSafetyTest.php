<?php

use App\Console\Commands\DeploymentCheckCommand;
use App\Models\CloudHook;
use App\Models\User;
use App\Support\Database\Dialect\DialectResolver;
use App\Support\Database\Dialect\Engine;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;

/**
 * REL-06: `mozia:deployment-check` judges whether a deployment is configured safely, not only
 * which capabilities it can serve. Every check carries a severity; only a critical one makes
 * the command exit non-zero, and no check prints a secret.
 */

/**
 * Run the check with --json and return [exit code, checks keyed by capability, raw output].
 * Under Artisan::call stderr shares the buffer, so the JSON document is cut off at its end.
 *
 * @return array{0: int, 1: array<string, array{capability: string, state: string, severity: string, detail: string}>, 2: string}
 */
function dcsRun(): array
{
    $code = Artisan::call('mozia:deployment-check', ['--json' => true]);
    $raw = Artisan::output();
    $json = substr($raw, 0, strpos($raw, "\n]") + 2);
    $checks = json_decode($json, true);

    expect($checks)->toBeArray('deployment-check produced no JSON: '.$raw);

    return [$code, array_column($checks, null, 'capability'), $raw];
}

/**
 * The critical rows the engine itself contributes on this build, whatever the
 * configuration: the security-path line while a security path has no SQL translation on
 * this engine yet (Stage 2: the MySQL family until DB-6..DB-8). Empty on PostgreSQL.
 *
 * @return list<string>
 */
function dcsEngineCriticals(): array
{
    $dialect = app(DialectResolver::class)->for();

    return $dialect->engine()->isSupported() && ! $dialect->capabilities()->securityPathsInSql()
        ? ['database_security_paths']
        : [];
}

/**
 * @param  array<string, array{severity: string}>  $checks
 * @return list<string>
 */
function dcsCriticals(array $checks): array
{
    return collect($checks)->where('severity', 'critical')->keys()->all();
}

/** A production-shaped configuration with nothing wrong in it. */
function dcsHealthyProduction(): void
{
    app()->detectEnvironment(fn (): string => 'production');
    config([
        'app.debug' => false,
        'mozia.registration.enabled' => false,
        'mozia.devtools.enabled' => false,
        'mozia.payments.enabled' => false,
        'billing.enabled' => false,
    ]);
}

test('a healthy production configuration passes with no critical finding', function (): void {
    dcsHealthyProduction();

    [$code, $checks] = dcsRun();

    expect($code)->toBe(dcsEngineCriticals() === [] ? 0 : 1)
        ->and(dcsCriticals($checks))->toBe(dcsEngineCriticals())
        ->and($checks['environment']['state'])->toBe('OK')
        ->and($checks['debug']['state'])->toBe('OK')
        ->and($checks['app_key']['state'])->toBe('OK')
        ->and($checks['writable_paths']['state'])->toBe('OK')
        ->and($checks['registration']['state'])->toBe('OK')
        ->and($checks['sample_accounts']['state'])->toBe('OK')
        ->and($checks['push']['state'])->toBe('DISABLED')
        ->and($checks['cloud_code']['state'])->toBe('DISABLED')
        ->and($checks['payments']['state'])->toBe('DISABLED')
        ->and($checks['billing']['state'])->toBe('DISABLED')
        ->and($checks['devtools']['state'])->toBe('DISABLED');
});

test('every check has a severity, and the excluded features do not fail a minimal deployment', function (): void {
    dcsHealthyProduction();

    [, $checks] = dcsRun();

    foreach ($checks as $check) {
        expect($check)->toHaveKeys(['capability', 'state', 'severity', 'detail'])
            ->and($check['severity'])->toBeIn(['critical', 'warning', 'info']);
    }

    foreach (['push', 'cloud_code', 'payments', 'billing', 'devtools', 'realtime'] as $optional) {
        expect($checks[$optional]['severity'])->not->toBe('critical', "{$optional} failed a minimal deployment");
    }
});

test('APP_DEBUG=true in production is a critical failure', function (): void {
    dcsHealthyProduction();
    config(['app.debug' => true]);

    [$code, $checks] = dcsRun();

    expect($code)->toBe(1)
        ->and($checks['debug']['state'])->toBe('FAIL')
        ->and($checks['debug']['severity'])->toBe('critical');
});

test('APP_DEBUG=true outside production is only a warning', function (): void {
    config(['app.debug' => true]);

    [, $checks] = dcsRun();

    expect($checks['debug']['state'])->toBe('WARN')
        ->and($checks['environment']['state'])->toBe('WARN');
});

test('a missing or malformed APP_KEY is a critical failure that never prints the key', function (): void {
    dcsHealthyProduction();

    config(['app.key' => '']);
    [$code, $checks] = dcsRun();
    expect($code)->toBe(1)->and($checks['app_key']['state'])->toBe('FAIL');

    $tooShort = 'base64:'.base64_encode('sixteen-byte-key');
    config(['app.key' => $tooShort]);
    [$code, $checks, $raw] = dcsRun();
    expect($code)->toBe(1)
        ->and($checks['app_key']['state'])->toBe('FAIL')
        ->and(str_contains($raw, $tooShort))->toBeFalse('APP_KEY printed')
        ->and(str_contains($raw, base64_encode('sixteen-byte-key')))->toBeFalse('APP_KEY printed');
});

test('open Dashboard registration in production is reported', function (): void {
    dcsHealthyProduction();
    config(['mozia.registration.enabled' => true]);

    [, $checks] = dcsRun();

    expect($checks['registration']['state'])->toBe('WARN')
        ->and($checks['registration']['detail'])->toContain('OPEN')
        ->and(dcsCriticals($checks))->toBe(dcsEngineCriticals());
});

test('a sample account is a critical failure in production and expected in development', function (): void {
    User::factory()->create(['email' => 'test@example.com']);

    [, $checks] = dcsRun();
    expect($checks['sample_accounts']['state'])->toBe('INFO');

    dcsHealthyProduction();
    [$code, $checks, $raw] = dcsRun();
    expect($code)->toBe(1)
        ->and($checks['sample_accounts']['state'])->toBe('FAIL')
        ->and(str_contains($raw, 'test@example.com'))->toBeFalse('account address printed');
});

test('a real account on a real domain is not mistaken for a sample', function (): void {
    dcsHealthyProduction();
    User::factory()->create(['email' => 'ops@examples.org']);
    User::factory()->create(['email' => 'owner@contest.io']);

    [, $checks] = dcsRun();

    expect($checks['sample_accounts']['state'])->toBe('OK');
});

test('unwritable runtime directories are a critical failure', function (): void {
    dcsHealthyProduction();
    $empty = sys_get_temp_dir().'/dcs-storage-'.bin2hex(random_bytes(4));
    mkdir($empty);
    app()->useStoragePath($empty);

    try {
        [$code, $checks] = dcsRun();
    } finally {
        rmdir($empty);
    }

    expect($code)->toBe(1)
        ->and($checks['writable_paths']['state'])->toBe('FAIL')
        ->and($checks['writable_paths']['detail'])->toContain('framework/sessions');
});

test('the PostgreSQL major is judged against the release contract', function (): void {
    $command = new class extends DeploymentCheckCommand
    {
        public function judge(int $versionNum): array
        {
            return $this->postgresVersionCheck($versionNum);
        }
    };

    expect($command->judge(150008)['state'])->toBe('FAIL')
        ->and($command->judge(160004)['state'])->toBe('OK')
        ->and($command->judge(180003)['state'])->toBe('WARN')
        ->and(DeploymentCheckCommand::SUPPORTED_POSTGRES_MAJOR)->toBe(16);
});

// REL-11B: the check is a runtime compatibility check. It used to print "Core 1.0 is
// certified on PostgreSQL 16" -- a release claim no version comparison can make, printed
// before any PostgreSQL 16 qualification had run -- and reported only the major.
test('the PostgreSQL check reports the exact version and never claims certification', function (): void {
    $command = new class extends DeploymentCheckCommand
    {
        public function judge(int $versionNum): array
        {
            return $this->postgresVersionCheck($versionNum);
        }
    };

    $older = $command->judge(150008);
    $target = $command->judge(160004);
    $newer = $command->judge(180003);

    expect($older['detail'])->toContain('PostgreSQL 15.8')->toContain('16')
        ->and($target['detail'])->toContain('PostgreSQL 16.4')->toContain('not release certification')
        ->and($newer['detail'])->toContain('PostgreSQL 18.3')->toContain('not been qualified');

    foreach ([$older, $target, $newer] as $row) {
        expect(stripos($row['detail'], 'certified'))->toBeFalse($row['detail']);
    }
});

test('the deployment check names the connected server version', function (): void {
    $engine = app(DialectResolver::class)->for()->engine();

    if ($engine === Engine::Postgres) {
        $num = (int) DB::selectOne('SHOW server_version_num')->server_version_num;
        $expected = 'PostgreSQL '.intdiv($num, 10000).'.'.($num % 10000);
    } elseif (! $engine->isSupported()) {
        $expected = Engine::Unsupported->label();
    } else {
        preg_match('/^\d+\.\d+\.\d+/', (string) DB::selectOne('select version() as v')->v, $m);
        $expected = $engine->label().' '.$m[0];
    }

    [, $checks] = dcsRun();

    expect($checks['database']['detail'])->toContain($expected)
        ->and(stripos($checks['database']['detail'], 'certified'))->toBeFalse();
});

test('payments claimed without the Stripe SDK is a critical failure', function (): void {
    expect(class_exists(\Stripe\Stripe::class))->toBeFalse('this test assumes stripe/stripe-php is absent');
    dcsHealthyProduction();
    config(['mozia.payments.enabled' => true]);

    [$code, $checks] = dcsRun();

    expect($code)->toBe(1)->and($checks['payments']['state'])->toBe('FAIL');
});

test('billing claimed without a billing provider is a critical failure', function (): void {
    dcsHealthyProduction();
    config(['billing.enabled' => true]);

    [$code, $checks] = dcsRun();

    expect($code)->toBe(1)->and($checks['billing']['state'])->toBe('FAIL');
});

test('push credentials are reported as unused without being printed', function (): void {
    dcsHealthyProduction();
    config(['mozia.push.fcm.server_key' => 'dcs-fcm-server-key-value']);

    [, $checks, $raw] = dcsRun();

    expect($checks['push']['state'])->toBe('WARN')
        ->and(dcsCriticals($checks))->toBe(dcsEngineCriticals())
        ->and(str_contains($raw, 'dcs-fcm-server-key-value'))->toBeFalse('credential printed');
});

test('active hooks that block writes are reported with the command that reviews them', function (): void {
    dcsHealthyProduction();
    // The factory's faker address is a sample one, which would fail this check on its own.
    $owner = User::factory()->create(['email' => 'owner@mozia-ops.io']);
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $collection = Collection::factory()->create(['app_id' => $app->id, 'schema' => null]);
    CloudHook::query()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'event_type' => 'beforeSave',
        'function_name' => 'fn',
        'active' => true,
    ]);

    [, $checks] = dcsRun();

    expect($checks['cloud_code']['state'])->toBe('WARN')
        ->and($checks['cloud_code']['detail'])->toContain('mozia:cloud-code-hooks')
        ->and(dcsCriticals($checks))->toBe(dcsEngineCriticals());
});

test('DevTools enabled in production are a warning, and fine in development', function (): void {
    config(['mozia.devtools.enabled' => true]);
    [, $checks] = dcsRun();
    expect($checks['devtools']['state'])->toBe('INFO');

    dcsHealthyProduction();
    config(['mozia.devtools.enabled' => true]);
    [, $checks] = dcsRun();
    expect($checks['devtools']['state'])->toBe('WARN');
});

/**
 * Functions Runtime (BETA) timeout invariant. The claim fence prevents a second EXECUTION, but the queue
 * re-reservation window (`retry_after`) and the worker `--timeout` are operator-owned: if they are not
 * above the max function wall-clock the runtime cannot reliably complete an async invocation.
 */
test('the functions row is DISABLED while the runtime is off', function (): void {
    config(['mozia.functions.available' => false]);
    [, $checks] = dcsRun();

    expect($checks['functions']['state'])->toBe('DISABLED')
        ->and(dcsCriticals($checks))->toBe(dcsEngineCriticals());
});

test('functions on with a retry_after above the max execution passes', function (): void {
    config([
        'mozia.functions.available' => true,
        'mozia.functions.max_timeout_ms' => 60000, // 60s
        'queue.default' => 'database',
        'queue.connections.database.retry_after' => 90, // > 60s
    ]);
    [, $checks] = dcsRun();

    expect($checks['functions']['state'])->toBe('OK')
        ->and($checks['functions']['detail'])->toContain('queue:work --timeout')
        ->and(dcsCriticals($checks))->toBe(dcsEngineCriticals());
});

test('a retry_after at or below the max execution warns (and fails in production)', function (): void {
    config([
        'mozia.functions.available' => true,
        'mozia.functions.max_timeout_ms' => 120000, // 120s — operator raised it past the default
        'queue.default' => 'database',
        'queue.connections.database.retry_after' => 90, // <= 120s: the queue re-dispatches a running job
    ]);
    [, $checks] = dcsRun();

    expect($checks['functions']['state'])->toBe('WARN')
        ->and($checks['functions']['detail'])->toContain('120s');

    // Same misconfiguration in production is a critical failure: the capability cannot be served.
    dcsHealthyProduction();
    config([
        'mozia.functions.available' => true,
        'mozia.functions.max_timeout_ms' => 120000,
        'queue.default' => 'database',
        'queue.connections.database.retry_after' => 90,
    ]);
    [$code, $checks] = dcsRun();

    expect($checks['functions']['state'])->toBe('FAIL')
        ->and($checks['functions']['severity'])->toBe('critical')
        ->and($code)->toBe(1);
});

test('functions on a sync queue warns that async invocations run inline', function (): void {
    config([
        'mozia.functions.available' => true,
        'queue.default' => 'sync',
    ]);
    [, $checks] = dcsRun();

    expect($checks['functions']['state'])->toBe('WARN')
        ->and($checks['functions']['detail'])->toContain('sync');
});
