<?php

use App\Enums\LifecycleHookEvent;
use App\Exceptions\LifecycleHooks\LifecycleHookRecursionException;
use App\Exceptions\LifecycleHooks\LifecycleHookRejectedException;
use App\Exceptions\LifecycleHooks\LifecycleHookUnavailableException;
use App\Models\LifecycleHook;
use App\Models\LifecycleHookExecution;
use App\Services\LifecycleHooks\BeforeHookRunner;
use App\Services\LifecycleHooks\HookContext;
use App\Services\Webhooks\Transport\WebhookTransport;
use App\Services\Webhooks\Transport\WebhookTransportResponse;
use Modules\Apps\app\Models\App;
use Tests\Feature\LifecycleHooks\Support\ProgrammableTransport;

uses(Illuminate\Foundation\Testing\RefreshDatabase::class);

beforeEach(function (): void {
    Illuminate\Support\Facades\Artisan::call('migrate', [
        '--path' => dirname(__DIR__, 3).'/database/migrations',
        '--realpath' => true,
    ]);
    config()->set('mozia.lifecycle_hooks.available', true);
    config()->set('mozia.lifecycle_hooks.before.max_depth', 3);
    config()->set('mozia.lifecycle_hooks.before.max_hooks_per_write', 10);

    $this->transport = new ProgrammableTransport;
    $this->app->instance(WebhookTransport::class, $this->transport);
    $this->runner = $this->app->make(BeforeHookRunner::class);
});

function lhApp(): App
{
    return App::factory()->create();
}

it('allows a create when the hook returns allow', function (): void {
    $app = lhApp();
    LifecycleHook::factory()->for($app)->event(LifecycleHookEvent::BeforeCreate)->create();
    $this->transport->respondJson(200, ['decision' => 'allow']);

    $out = $this->runner->run($app, null, 'create', ['name' => 'x'], null, null, HookContext::fresh());

    expect($out)->toBe(['name' => 'x']);
    expect(LifecycleHookExecution::where('outcome', 'allowed')->count())->toBe(1);
});

it('rejects the write when the hook returns reject (fail-closed)', function (): void {
    $app = lhApp();
    LifecycleHook::factory()->for($app)->event(LifecycleHookEvent::BeforeCreate)->create();
    $this->transport->respondJson(200, ['decision' => 'reject', 'reason' => 'nope']);

    expect(fn () => $this->runner->run($app, null, 'create', ['a' => 1], null, null, HookContext::fresh()))
        ->toThrow(LifecycleHookRejectedException::class);
    expect(LifecycleHookExecution::where('outcome', 'rejected')->count())->toBe(1);
});

it('applies a transform only when the hook permits transformation', function (): void {
    $app = lhApp();
    // transform NOT allowed → data ignored, outcome allowed
    $plain = LifecycleHook::factory()->for($app)->event(LifecycleHookEvent::BeforeCreate)->create(['url' => 'https://a.test/h', 'priority' => 0]);
    $this->transport->respondJson(200, ['decision' => 'allow', 'data' => ['name' => 'HACKED']], 'https://a.test/h');
    $out = $this->runner->run($app, null, 'create', ['name' => 'x'], null, null, HookContext::fresh());
    expect($out)->toBe(['name' => 'x']);

    // transform allowed → data replaced, outcome transformed
    $plain->delete();
    LifecycleHook::factory()->for($app)->transforming()->event(LifecycleHookEvent::BeforeCreate)->create(['url' => 'https://b.test/h']);
    $this->transport->respondJson(200, ['decision' => 'allow', 'data' => ['name' => 'CLEANED']], 'https://b.test/h');
    $out2 = $this->runner->run($app, null, 'create', ['name' => 'x'], null, null, HookContext::fresh());
    expect($out2)->toBe(['name' => 'CLEANED']);
    expect(LifecycleHookExecution::where('outcome', 'transformed')->count())->toBe(1);
});

it('fails closed when an active before hook is unavailable (non-200 / connection error / timeout)', function (): void {
    $app = lhApp();
    LifecycleHook::factory()->for($app)->event(LifecycleHookEvent::BeforeCreate)->create(['url' => 'https://down.test/h']);

    // connection failure
    $this->transport->failWith('connection_error', 'https://down.test/h');
    expect(fn () => $this->runner->run($app, null, 'create', ['a' => 1], null, null, HookContext::fresh()))
        ->toThrow(LifecycleHookUnavailableException::class);

    // non-200
    $this->transport = new ProgrammableTransport;
    $this->app->instance(WebhookTransport::class, $this->transport);
    $this->runner = $this->app->make(BeforeHookRunner::class);
    $this->transport->respondRaw(WebhookTransportResponse::http(500, 'err'), 'https://down.test/h');
    expect(fn () => $this->runner->run($app, null, 'create', ['a' => 1], null, null, HookContext::fresh()))
        ->toThrow(LifecycleHookUnavailableException::class);
});

it('runs hooks in deterministic priority then id order, chaining transforms', function (): void {
    $app = lhApp();
    LifecycleHook::factory()->for($app)->transforming()->event(LifecycleHookEvent::BeforeCreate)->create(['url' => 'https://second.test/h', 'priority' => 10]);
    LifecycleHook::factory()->for($app)->transforming()->event(LifecycleHookEvent::BeforeCreate)->create(['url' => 'https://first.test/h', 'priority' => 1]);
    $this->transport->respondJson(200, ['decision' => 'allow', 'data' => ['step' => 'first']], 'https://first.test/h');
    $this->transport->respondJson(200, ['decision' => 'allow', 'data' => ['step' => 'second']], 'https://second.test/h');

    $out = $this->runner->run($app, null, 'create', ['step' => 'initial'], null, null, HookContext::fresh());

    expect($out)->toBe(['step' => 'second']);
    expect($this->transport->calls[0]['url'])->toBe('https://first.test/h');
    expect($this->transport->calls[1]['url'])->toBe('https://second.test/h');
});

it('blocks when recursion depth is exceeded (fail-closed)', function (): void {
    $app = lhApp();
    LifecycleHook::factory()->for($app)->event(LifecycleHookEvent::BeforeCreate)->create();
    $this->transport->respondJson(200, ['decision' => 'allow']);

    expect(fn () => $this->runner->run($app, null, 'create', ['a' => 1], null, null, HookContext::fresh([], 3)))
        ->toThrow(LifecycleHookRecursionException::class);
    expect($this->transport->calls)->toBe([]); // no outbound call made
});

it('is a no-op (zero calls) when no active hook matches', function (): void {
    $app = lhApp();
    LifecycleHook::factory()->for($app)->inactive()->event(LifecycleHookEvent::BeforeCreate)->create();

    $out = $this->runner->run($app, null, 'create', ['a' => 1], null, null, HookContext::fresh());
    expect($out)->toBe(['a' => 1]);
    expect($this->transport->calls)->toBe([]);
});

it('signs the request with Mozia-Hook headers over the raw body', function (): void {
    $app = lhApp();
    $hook = LifecycleHook::factory()->for($app)->event(LifecycleHookEvent::BeforeCreate)->create(['url' => 'https://sig.test/h']);
    $this->transport->respondJson(200, ['decision' => 'allow'], 'https://sig.test/h');

    $this->runner->run($app, null, 'create', ['a' => 1], null, null, HookContext::fresh());

    $call = $this->transport->calls[0];
    expect($call['method'])->toBe('exchange');
    expect($call['headers']['Mozia-Hook-Event'])->toBe('beforeCreate');
    expect($call['headers']['Mozia-Hook-Phase'])->toBe('before');
    expect($call['headers']['Mozia-Hook-Signature'])->toStartWith('v1=');
    // signature verifies over "{timestamp}.{rawBody}" with the hook secret
    $signer = app(\App\Services\Webhooks\Signing\WebhookSigner::class);
    $ts = (int) $call['headers']['Mozia-Hook-Timestamp'];
    expect($signer->verify($hook->secretHex(), $ts, $call['body'], $call['headers']['Mozia-Hook-Signature']))->toBeTrue();
});

it('runs the specific event before the generic Save event regardless of id/priority', function (): void {
    $app = lhApp();
    // beforeSave created FIRST (lower id), same priority — must still run AFTER beforeCreate (specific).
    LifecycleHook::factory()->for($app)->transforming()->event(LifecycleHookEvent::BeforeSave)->create(['url' => 'https://save.test/h', 'priority' => 0]);
    LifecycleHook::factory()->for($app)->transforming()->event(LifecycleHookEvent::BeforeCreate)->create(['url' => 'https://create.test/h', 'priority' => 0]);
    $this->transport->respondJson(200, ['decision' => 'allow'], 'https://create.test/h');
    $this->transport->respondJson(200, ['decision' => 'allow'], 'https://save.test/h');

    $this->runner->run($app, null, 'create', ['a' => 1], null, null, HookContext::fresh());

    expect($this->transport->calls[0]['url'])->toBe('https://create.test/h'); // specific first
    expect($this->transport->calls[1]['url'])->toBe('https://save.test/h');   // generic second
});
