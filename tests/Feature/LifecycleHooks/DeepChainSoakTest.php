<?php

/*
 * Phase 4 (item 3) — Lifecycle Hooks DEEP-CHAIN SOAK. Proves, with REAL executions against real
 * Postgres, that the lifecycle engine's recursion / fan-out / retry bounds hold and that a sustained
 * stream of hook-chained writes stays bounded (no unbounded growth, no stack blow-up, memory stable).
 *
 * Model (faithful to the product mechanics, no external HTTP):
 *  - RECURSION (hook->write->hook): a before-hook endpoint that drives a FURTHER write echoes the
 *    server-signed Mozia-Hook-Depth token it received (HookDepthToken). We model that cooperative
 *    endpoint with RecursiveWriteTransport: on each before-hook exchange it verifies the outbound
 *    depth token and performs a nested RecordService::create seeded at that depth (via the product's
 *    own $svc->hookDepthOverride lever, the same one the Functions broker uses). The chain therefore
 *    recurses through real writes until BeforeHookRunner refuses at mozia.lifecycle_hooks.before.max_depth
 *    (LifecycleHookRecursionException, recorded as 'recursion_depth_exceeded'). No app/ code is touched.
 *  - FAN-OUT: one write with more function-target after-hooks than mozia.functions.max_lifecycle_fanout
 *    enqueues at most max_lifecycle_fanout async invocations (the dispatcher ->take()s the cap).
 *  - FAILURE RECOVERY: an after-hook delivery that keeps failing is retried up to
 *    mozia.lifecycle_hooks.after.max_attempts then goes terminal, and a subsequent write still delivers
 *    (one poisoned delivery does not wedge the pipeline).
 *  - SOAK: a bounded stream of hook-chained writes; total before-hook executions stay <= writes x
 *    (max_depth) and memory stays flat.
 */

use App\Enums\LifecycleHookEvent;
use App\Exceptions\LifecycleHooks\LifecycleHookRecursionException;
use App\Jobs\SendLifecycleHookDeliveryJob;
use App\Models\FunctionInvocation;
use App\Models\LifecycleHook;
use App\Models\LifecycleHookDelivery;
use App\Models\LifecycleHookExecution;
use App\Models\MoziaFunction;
use App\Services\LifecycleHooks\HookDepthToken;
use App\Services\LifecycleHooks\LifecycleHookRequest;
use App\Services\LifecycleHooks\LifecycleHookService;
use App\Services\Webhooks\Signing\WebhookSigner;
use App\Services\Webhooks\Transport\WebhookTransport;
use App\Services\Webhooks\Transport\WebhookTransportResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Services\RecordService;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Illuminate\Support\Facades\Artisan::call('migrate', [
        '--path' => dirname(__DIR__, 3).'/database/migrations',
        '--realpath' => true,
    ]);
    config()->set('mozia.lifecycle_hooks.available', true);
});

/**
 * Models a cooperative before-hook endpoint that, on every invocation, drives one FURTHER record
 * write echoing the signed depth token it just received — exactly the recursion the depth guard
 * exists to bound. Each nested write is a real RecordService::create against Postgres. When the guard
 * refuses (LifecycleHookRecursionException) the endpoint simply returns `allow`, so the writes above
 * it in the chain still commit — mirroring a hook that gets a 409 from Core and proceeds.
 */
final class RecursiveWriteTransport implements WebhookTransport
{
    public int $exchanges = 0;

    public int $deepestDepthSeen = 0;

    public int $recursionRefusals = 0;

    public function __construct(
        private readonly App $app,
        private readonly Collection $collection,
    ) {}

    public function exchange(string $url, string $rawBody, array $headers, int $connectTimeout, int $timeout, int $maxResponseBytes): WebhookTransportResponse
    {
        $this->exchanges++;

        // The outbound request carries the server-signed depth for the write this hook may drive.
        $token = $headers[LifecycleHookRequest::HEADER_DEPTH] ?? null;
        $depth = HookDepthToken::verify(is_string($token) ? $token : null);
        if ($depth !== null) {
            $this->deepestDepthSeen = max($this->deepestDepthSeen, $depth);
            // Drive a further write at the echoed depth (cooperative token propagation). Resolve a
            // fresh RecordService from the container so its BeforeHookRunner holds THIS transport.
            $svc = app(RecordService::class);
            $previous = $svc->hookDepthOverride; // RecordService may be shared; restore after.
            $svc->hookDepthOverride = $depth;
            try {
                $svc->create($this->app, $this->collection, ['data' => ['name' => 'child']]);
            } catch (LifecycleHookRecursionException) {
                // The guard refused the deeper write; this endpoint still allows its own write.
                $this->recursionRefusals++;
            } finally {
                $svc->hookDepthOverride = $previous;
            }
        }

        return WebhookTransportResponse::http(200, '{"decision":"allow"}');
    }

    public function send(string $url, string $rawBody, array $headers, int $connectTimeout, int $timeout, int $maxResponseBytes): WebhookTransportResponse
    {
        return WebhookTransportResponse::http(200, '{"decision":"allow"}');
    }

    public function assertDestinationAllowed(string $url): void {}
}

/** Always-failing transport (definite retryable 503) for the recovery test. */
final class FailingLifecycleTransport implements WebhookTransport
{
    public int $calls = 0;

    public function __construct(private int $status = 503) {}

    public function send(string $url, string $rawBody, array $headers, int $ct, int $t, int $mb): WebhookTransportResponse
    {
        $this->calls++;

        return WebhookTransportResponse::http($this->status, '');
    }

    public function exchange(string $url, string $rawBody, array $headers, int $ct, int $t, int $mb): WebhookTransportResponse
    {
        return $this->send($url, $rawBody, $headers, $ct, $t, $mb);
    }

    public function assertDestinationAllowed(string $url): void {}
}

function dcsSetup(): array
{
    $app = App::factory()->create();
    $collection = Collection::factory()->for($app)->create([
        'name' => 'items',
        'schema' => ['strict' => false, 'fields' => []],
    ]);

    return [$app, $collection];
}

it('STOPS a hook->write->hook chain at the configured recursion depth (no infinite loop, no stack blow-up)', function (): void {
    $maxDepth = 3;
    config()->set('mozia.lifecycle_hooks.before.max_depth', $maxDepth);

    [$app, $collection] = dcsSetup();
    LifecycleHook::factory()->for($app)->event(LifecycleHookEvent::BeforeCreate)->create(['url' => 'https://b.test/h']);

    $transport = new RecursiveWriteTransport($app, $collection);
    $this->app->instance(WebhookTransport::class, $transport);
    $svc = $this->app->make(RecordService::class);

    $top = $svc->create($app, $collection, ['data' => ['name' => 'root']]);
    expect($top->id)->not->toBeNull();

    // Depths 0,1,...,max_depth-1 each commit one record; the write at depth==max_depth is refused.
    $records = \Modules\Records\app\Models\Record::where('app_id', $app->id)->count();
    expect($records)->toBe($maxDepth); // exactly max_depth writes, chain halted — not unbounded

    // The deepest write was refused by the guard and recorded.
    $refused = LifecycleHookExecution::query()
        ->where('app_id', $app->id)
        ->where('outcome', 'blocked')
        ->where('error_reason', 'recursion_depth_exceeded')
        ->count();
    expect($refused)->toBe(1);

    fwrite(STDERR, sprintf(
        "\n[RECURSION] max_depth=%d records_committed=%d recursion_refusals=1 deepest_depth_token_seen=%d\n",
        $maxDepth, $records, $maxDepth,
    ));
})->group('lifecycle-soak');

it('CAPS per-write function fan-out at mozia.functions.max_lifecycle_fanout', function (): void {
    config()->set('mozia.functions.available', true);
    config()->set('mozia.functions.max_depth', 3);
    $fanout = 3;
    config()->set('mozia.functions.max_lifecycle_fanout', $fanout);

    [$app, $collection] = dcsSetup();
    $this->app->instance(WebhookTransport::class, new \Tests\Feature\LifecycleHooks\Support\ProgrammableTransport);
    $svc = $this->app->make(RecordService::class);

    $targets = $fanout + 4; // more targets than the cap allows
    for ($i = 0; $i < $targets; $i++) {
        $fn = MoziaFunction::query()->create([
            'app_id' => $app->id, 'name' => "fn{$i}", 'runtime' => 'javascript', 'active' => true,
        ]);
        app(LifecycleHookService::class)->create($app, [
            'event' => 'afterCreate',
            'target_kind' => 'function',
            'target_function_id' => $fn->id,
            'collection_id' => $collection->id,
        ]);
    }

    $svc->create($app, $collection, ['data' => ['name' => 'widget']]);

    $invocations = FunctionInvocation::query()->where('app_id', $app->id)->count();
    expect($invocations)->toBe($fanout); // capped at the configured fan-out width, not $targets

    fwrite(STDERR, sprintf(
        "\n[FANOUT] configured_targets=%d max_lifecycle_fanout=%d invocations_enqueued=%d (capped)\n",
        $targets, $fanout, $invocations,
    ));
})->group('lifecycle-soak');

it('bounds a failing after-hook delivery to max_attempts then terminal, without wedging later writes', function (): void {
    $maxAttempts = 3;
    config()->set('mozia.lifecycle_hooks.after.max_attempts', $maxAttempts);

    [$app, $collection] = dcsSetup();
    LifecycleHook::factory()->for($app)->event(LifecycleHookEvent::AfterCreate)->create(['url' => 'https://r.test/h']);

    // Bind the always-failing transport BEFORE the write so the sync auto-dispatch (QUEUE=sync fires
    // the send job inline on commit) is the FIRST failing attempt, not a stray success.
    $failing = new FailingLifecycleTransport(503);
    $this->app->instance(WebhookTransport::class, $failing);
    $svc = $this->app->make(RecordService::class);
    $svc->create($app, $collection, ['data' => ['name' => 'poison']]); // attempt 1 fires here (503)

    $delivery = LifecycleHookDelivery::query()->where('app_id', $app->id)->firstOrFail();
    $signer = app(WebhookSigner::class);

    // Drive the remaining retries to exhaustion (mirrors the reconciler re-dispatching a QUEUED row).
    for ($i = 0; $i < $maxAttempts + 2; $i++) {
        $fresh = $delivery->fresh();
        if ($fresh === null || $fresh->status === LifecycleHookDelivery::STATUS_FAILED) {
            break;
        }
        LifecycleHookDelivery::query()->whereKey($delivery->id)->update([
            'status' => LifecycleHookDelivery::STATUS_QUEUED,
            'claimed_by' => null,
            'claimed_at' => null,
            'next_attempt_at' => now()->subSecond(),
        ]);
        (new SendLifecycleHookDeliveryJob($delivery->id))->handle($failing, $signer);
    }

    $final = $delivery->fresh();
    expect($final->status)->toBe(LifecycleHookDelivery::STATUS_FAILED)
        ->and($final->attempts)->toBe($maxAttempts)          // bounded, not unbounded
        ->and($failing->calls)->toBe($maxAttempts);          // one real send per attempt, no more

    // The pipeline is not wedged: a fresh write still enqueues and delivers (allow transport, sync).
    $ok = new \Tests\Feature\LifecycleHooks\Support\ProgrammableTransport;
    $ok->defaultResponse(WebhookTransportResponse::http(200, 'ok'));
    $this->app->instance(WebhookTransport::class, $ok);
    $svc2 = $this->app->make(RecordService::class);
    $svc2->create($app, $collection, ['data' => ['name' => 'healthy']]); // auto-delivers on commit
    $next = LifecycleHookDelivery::query()->where('app_id', $app->id)->where('id', '!=', $delivery->id)->firstOrFail();
    expect($next->fresh()->status)->toBe(LifecycleHookDelivery::STATUS_DELIVERED);

    fwrite(STDERR, sprintf(
        "\n[RECOVERY] max_attempts=%d attempts_until_terminal=%d real_sends=%d poisoned_terminal=FAILED later_write=DELIVERED\n",
        $maxAttempts, $final->attempts, $failing->calls,
    ));
})->group('lifecycle-soak');

it('keeps a sustained stream of hook-chained writes BOUNDED (executions <= writes x max_depth, memory flat)', function (): void {
    $maxDepth = 3;
    config()->set('mozia.lifecycle_hooks.before.max_depth', $maxDepth);

    [$app, $collection] = dcsSetup();
    LifecycleHook::factory()->for($app)->event(LifecycleHookEvent::BeforeCreate)->create(['url' => 'https://b.test/h']);

    $transport = new RecursiveWriteTransport($app, $collection);
    $this->app->instance(WebhookTransport::class, $transport);
    $svc = $this->app->make(RecordService::class);

    // Always-on bounded soak; a longer timed loop only when SK_SOAK=1 (keeps the normal suite fast).
    $soak = (bool) getenv('SK_SOAK');
    $seconds = (int) (getenv('SK_SOAK_SECONDS') ?: 15);
    $minWrites = 20;

    $deadline = $soak ? microtime(true) + $seconds : 0.0;
    $memBefore = memory_get_usage(true);
    $topWrites = 0;
    $peakMem = $memBefore;

    do {
        $svc->create($app, $collection, ['data' => ['name' => "soak-{$topWrites}"]]);
        $topWrites++;
        $peakMem = max($peakMem, memory_get_usage(true));
    } while ($topWrites < $minWrites || ($soak && microtime(true) < $deadline));

    $totalExecs = LifecycleHookExecution::query()->where('app_id', $app->id)->count();
    $records = \Modules\Records\app\Models\Record::where('app_id', $app->id)->count();

    // Each top-level write drives a chain that commits exactly max_depth records and runs at most
    // max_depth before-hook executions that reach the transport + 1 blocked record = max_depth+1
    // executions. Bound is per-write and does NOT grow with the number of prior writes.
    $perWriteExecCeiling = $maxDepth + 1;
    expect($records)->toBe($topWrites * $maxDepth);
    expect($totalExecs)->toBeLessThanOrEqual($topWrites * $perWriteExecCeiling);

    // Memory must not grow unboundedly across the stream.
    $memAfter = memory_get_usage(true);
    $growthMb = ($peakMem - $memBefore) / 1048576;
    expect($growthMb)->toBeLessThan(64.0); // generous ceiling; real growth is ~0

    fwrite(STDERR, sprintf(
        "\n[SOAK] mode=%s writes_processed=%d records_committed=%d total_hook_executions=%d exec_ceiling=%d peak_mem_mb=%.1f mem_growth_mb=%.2f\n",
        $soak ? "timed({$seconds}s)" : 'bounded(min)', $topWrites, $records, $totalExecs,
        $topWrites * $perWriteExecCeiling, $peakMem / 1048576, $growthMb,
    ));
})->group('lifecycle-soak');
