<?php

/*
 * Controlled local real-HTTP end-to-end acceptance for Lifecycle Hooks (Core 1.5.0), using the REAL
 * SafeCurlWebhookTransport (no fake) against a loopback receiver. Gated behind MOZIA_E2E=true.
 * Proves live: a correctly-signed before/after request independently verified over the raw body;
 * reject/transform honoured; fail-closed on 500/malformed/timeout; a 302 NOT followed; after-hook
 * durable delivery + retry; an oversized response bounded.
 */

use App\Enums\LifecycleHookEvent;
use App\Exceptions\LifecycleHooks\LifecycleHookRejectedException;
use App\Exceptions\LifecycleHooks\LifecycleHookUnavailableException;
use App\Jobs\SendLifecycleHookDeliveryJob;
use App\Models\LifecycleHook;
use App\Models\LifecycleHookDelivery;
use App\Services\LifecycleHooks\BeforeHookRunner;
use App\Services\LifecycleHooks\HookContext;
use App\Services\Webhooks\Signing\WebhookSigner;
use App\Services\Webhooks\Transport\IpAddressPolicy;
use App\Services\Webhooks\Transport\SafeCurlWebhookTransport;
use App\Services\Webhooks\Transport\SystemDnsResolver;
use App\Services\Webhooks\Transport\WebhookTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\Apps\app\Models\App;

uses(RefreshDatabase::class);

const LH_E2E_PORT = 58081;
const LH_E2E_SECRET = 'b1b2c3d4e5f60718293a4b5c6d7e8f90112233445566778899aabbccddeeff01';

beforeEach(function () {
    if (getenv('MOZIA_E2E') !== 'true') {
        $this->markTestSkipped('Lifecycle E2E: set MOZIA_E2E=true to run.');
    }
    \Illuminate\Support\Facades\Artisan::call('migrate', [
        '--path' => dirname(__DIR__, 3).'/database/migrations', '--realpath' => true,
    ]);
    config()->set('mozia.lifecycle_hooks.available', true);
    config()->set('mozia.lifecycle_hooks.before.timeout', 2);
    config()->set('mozia.lifecycle_hooks.before.connect_timeout', 1);

    $this->lhLog = sys_get_temp_dir().'/mozia-lh-e2e-'.getmypid().'.jsonl';
    @unlink($this->lhLog);
    @unlink($this->lhLog.'.flaky');
    $receiver = __DIR__.'/Support/lifecycle-receiver.php';
    $env = ['E2E_LOG' => $this->lhLog, 'E2E_SECRET' => LH_E2E_SECRET, 'E2E_FLAKY_SUCCEED_ON' => '2', 'E2E_SLOW_SECONDS' => '20'];
    $cmd = ['php', '-S', '127.0.0.1:'.LH_E2E_PORT, '-t', __DIR__.'/Support', $receiver];
    $this->lhProc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_merge(getenv() ?: [], $env));
    $this->lhPipes = $pipes;
    $up = false;
    for ($i = 0; $i < 100; $i++) {
        $c = @fsockopen('127.0.0.1', LH_E2E_PORT, $e, $s, 0.1);
        if ($c) {
            fclose($c);
            $up = true;
            break;
        }
        usleep(50_000);
    }
    expect($up)->toBeTrue('receiver did not start');

    // Test-scoped destination policy for the SSRF transport (permits the loopback only).
    config()->set('mozia.webhooks.allow_private', true);
    config()->set('mozia.webhooks.allowed_schemes', ['http', 'https']);
    config()->set('mozia.webhooks.allowed_ports', [LH_E2E_PORT, 443]);
    $this->app->instance(WebhookTransport::class, SafeCurlWebhookTransport::fromConfig(new SystemDnsResolver, IpAddressPolicy::fromConfig()));
    $this->runner = $this->app->make(BeforeHookRunner::class);
});

afterEach(function () {
    if (isset($this->lhProc) && is_resource($this->lhProc)) {
        proc_terminate($this->lhProc);
        foreach (($this->lhPipes ?? []) as $p) {
            if (is_resource($p)) {
                @fclose($p);
            }
        }
        proc_close($this->lhProc);
    }
    @unlink($this->lhLog ?? '');
    @unlink(($this->lhLog ?? '').'.flaky');
});

function lhLogRead(string $f): array
{
    return is_file($f) ? array_values(array_filter(array_map(fn ($l) => json_decode($l, true), file($f, FILE_IGNORE_NEW_LINES)))) : [];
}
function lhUrl(string $path): string
{
    return 'http://127.0.0.1:'.LH_E2E_PORT.$path;
}
function lhHook(App $app, string $path, LifecycleHookEvent $event, array $o = []): LifecycleHook
{
    return LifecycleHook::create(array_merge([
        'app_id' => $app->id, 'collection_id' => null, 'event' => $event->value, 'phase' => str_starts_with($event->value, 'before') ? 'before' : 'after',
        'url' => lhUrl($path), 'signing_secret' => ['secret' => LH_E2E_SECRET], 'secret_version' => 1,
        'active' => true, 'priority' => 0, 'transform_allowed' => false,
    ], $o));
}

it('E2E before-hook allow: real signed request, independently verified over the raw body', function () {
    $app = App::factory()->create();
    lhHook($app, '/allow', LifecycleHookEvent::BeforeCreate);
    $out = $this->runner->run($app, null, 'create', ['n' => 1], null, null, HookContext::fresh());
    expect($out)->toBe(['n' => 1]);
    $log = lhLogRead($this->lhLog);
    expect($log)->toHaveCount(1);
    expect($log[0]['sig_ok'])->toBeTrue();      // receiver independently verified the HMAC over the raw body
    expect($log[0]['event'])->toBe('beforeCreate');
    expect($log[0]['phase'])->toBe('before');
});

it('E2E before-hook reject fails the write', function () {
    $app = App::factory()->create();
    lhHook($app, '/reject', LifecycleHookEvent::BeforeCreate);
    expect(fn () => $this->runner->run($app, null, 'create', ['n' => 1], null, null, HookContext::fresh()))
        ->toThrow(LifecycleHookRejectedException::class);
});

it('E2E before-hook transform rewrites the data', function () {
    $app = App::factory()->create();
    lhHook($app, '/transform', LifecycleHookEvent::BeforeCreate, ['transform_allowed' => true]);
    $out = $this->runner->run($app, null, 'create', ['name' => 'dirty'], null, null, HookContext::fresh());
    expect($out)->toBe(['name' => 'CLEAN', 'added' => true]);
});

it('E2E before-hook is fail-closed on 500, malformed body, and timeout; 302 is not followed', function () {
    $app = App::factory()->create();
    foreach (['/fail', '/malformed', '/redirect'] as $path) {
        $app2 = App::factory()->create();
        lhHook($app2, $path, LifecycleHookEvent::BeforeCreate);
        expect(fn () => $this->runner->run($app2, null, 'create', ['n' => 1], null, null, HookContext::fresh()))
            ->toThrow(LifecycleHookUnavailableException::class);
    }
    // timeout: /slow sleeps beyond the 2s before.timeout
    $app3 = App::factory()->create();
    lhHook($app3, '/slow', LifecycleHookEvent::BeforeCreate, ['timeout_ms' => 1500]);
    expect(fn () => $this->runner->run($app3, null, 'create', ['n' => 1], null, null, HookContext::fresh()))
        ->toThrow(LifecycleHookUnavailableException::class);
});

it('E2E after-hook delivers durably on 200 and retries a flaky endpoint to success', function () {
    $app = App::factory()->create();
    $okHook = lhHook($app, '/ok', LifecycleHookEvent::AfterCreate);
    $signer = app(WebhookSigner::class);

    $delivery = LifecycleHookDelivery::create([
        'hook_id' => $okHook->id, 'app_id' => $app->id, 'event' => 'afterCreate', 'target_url' => lhUrl('/ok'),
        'record_id' => '1', 'payload' => json_encode(['event' => 'afterCreate', 'correlation_id' => (string) Str::uuid()]),
        'correlation_id' => (string) Str::uuid(), 'status' => 'queued', 'attempts' => 0, 'next_attempt_at' => now(),
    ]);
    (new SendLifecycleHookDeliveryJob($delivery->id))->handle(app(WebhookTransport::class), $signer);
    expect($delivery->refresh()->status)->toBe('delivered');
    $log = lhLogRead($this->lhLog);
    expect(end($log)['sig_ok'])->toBeTrue();   // after-hook request independently verified

    // flaky: 500 then 200 — two job runs reach delivered.
    $flaky = lhHook($app, '/flaky', LifecycleHookEvent::AfterCreate, ['url' => lhUrl('/flaky')]);
    $fd = LifecycleHookDelivery::create([
        'hook_id' => $flaky->id, 'app_id' => $app->id, 'event' => 'afterCreate', 'target_url' => lhUrl('/flaky'),
        'record_id' => '2', 'payload' => json_encode(['event' => 'afterCreate']), 'correlation_id' => (string) Str::uuid(),
        'status' => 'queued', 'attempts' => 0, 'next_attempt_at' => now(),
    ]);
    (new SendLifecycleHookDeliveryJob($fd->id))->handle(app(WebhookTransport::class), $signer);
    expect($fd->refresh()->status)->toBe('retry_pending');
    $fd->update(['next_attempt_at' => now()->subMinute()]);
    (new SendLifecycleHookDeliveryJob($fd->id))->handle(app(WebhookTransport::class), $signer);
    expect($fd->refresh()->status)->toBe('delivered');
});

it('E2E after-hook bounds an oversized response body', function () {
    $app = App::factory()->create();
    $big = lhHook($app, '/big', LifecycleHookEvent::AfterCreate);
    $d = LifecycleHookDelivery::create([
        'hook_id' => $big->id, 'app_id' => $app->id, 'event' => 'afterCreate', 'target_url' => lhUrl('/big'),
        'record_id' => '3', 'payload' => json_encode(['event' => 'afterCreate']), 'correlation_id' => (string) Str::uuid(),
        'status' => 'queued', 'attempts' => 0, 'next_attempt_at' => now(),
    ]);
    (new SendLifecycleHookDeliveryJob($d->id))->handle(app(WebhookTransport::class), app(WebhookSigner::class));
    $d->refresh();
    expect($d->status)->toBe('delivered');
    expect(strlen((string) $d->response_summary))->toBeLessThanOrEqual((int) config('mozia.lifecycle_hooks.after.max_response_bytes', 2048));
});
