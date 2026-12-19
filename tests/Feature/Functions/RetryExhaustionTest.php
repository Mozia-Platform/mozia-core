<?php

/*
 * Phase 3 — delivery reliability (functions). A function invocation runs OUT-OF-PROCESS; a worker
 * killed between the fenced claim (which increments `attempts`) and the fenced record write leaves a
 * Processing row the reconciler re-dispatches. The claim-time guard in FunctionRunner::run()
 * terminalizes it once attempts exceed max_attempts — under the claimer's fence, never the reconciler
 * — as a terminal Failed/RETRY_EXHAUSTED whose outcome is UNKNOWN (the sandbox may already have run
 * and produced broker side effects; at-least-once, duplicate execution is possible and documented).
 *
 * The guard runs BEFORE the (final, non-substitutable) FunctionInvoker is reached, so these cases
 * need no Deno sandbox: the unique RETRY_EXHAUSTED outcome proves the guard fired, and letting an
 * at-budget invocation fall through to the ordinary FUNCTION_INACTIVE rejection proves it did NOT.
 * The throwing-worker crash-loop is proven end-to-end in the webhook/lifecycle/push suites, which
 * share this exact guard mechanism via a substitutable transport/provider.
 */

use App\Enums\FunctionInvocationStatus;
use App\Models\FunctionInvocation;
use App\Models\MoziaFunction;
use App\Services\Functions\FunctionRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\Apps\app\Models\App;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Illuminate\Support\Facades\Artisan::call('migrate', [
        '--path' => dirname(__DIR__, 3).'/database/migrations',
        '--realpath' => true,
    ]);
    config()->set('mozia.functions.available', true);
});

function fnFunction(App $app, bool $active = true): MoziaFunction
{
    return MoziaFunction::query()->create([
        'app_id' => $app->id,
        'name' => 'fn'.bin2hex(random_bytes(4)),
        'runtime' => 'javascript',
        'invoke_auth' => 'server',
        'active' => $active,
    ]);
}

function fnInvocation(MoziaFunction $fn, array $attrs = []): FunctionInvocation
{
    return FunctionInvocation::query()->create(array_merge([
        'function_id' => $fn->id,
        'app_id' => $fn->app_id,
        'correlation_id' => (string) Str::uuid(),
        'mode' => 'async',
        'trigger' => 'api',
        'depth' => 0,
        'status' => FunctionInvocationStatus::Queued->value,
        'attempts' => 0,
    ], $attrs));
}

it('terminalizes an over-budget claim as RETRY_EXHAUSTED without executing', function (): void {
    config()->set('mozia.functions.max_attempts', 3);
    $app = App::factory()->create();
    $fn = fnFunction($app, active: true);
    $invocation = fnInvocation($fn, ['attempts' => 3]); // claim → 4 > 3

    app(FunctionRunner::class)->run($invocation->id);

    $fresh = $invocation->fresh();
    expect($fresh->status)->toBe(FunctionInvocationStatus::Failed) // terminal
        ->and($fresh->error_code)->toBe('RETRY_EXHAUSTED')
        ->and($fresh->attempts)->toBe(4)
        ->and($fresh->claimed_by)->toBeNull()
        ->and($fresh->finished_at)->not->toBeNull();
});

it('does NOT fire the guard on the final allowed attempt (falls through to normal handling)', function (): void {
    config()->set('mozia.functions.max_attempts', 3);
    $app = App::factory()->create();
    $fn = fnFunction($app, active: false); // inactive → the run path rejects it, proving the guard was passed
    $invocation = fnInvocation($fn, ['attempts' => 2]); // claim → 3 == max (a legitimate final attempt)

    app(FunctionRunner::class)->run($invocation->id);

    $fresh = $invocation->fresh();
    expect($fresh->status)->toBe(FunctionInvocationStatus::Rejected)
        ->and($fresh->error_code)->toBe('FUNCTION_INACTIVE') // reached the execution path, not the guard
        ->and($fresh->attempts)->toBe(3);
});

it('honours a non-default max_attempts for the guard', function (): void {
    config()->set('mozia.functions.max_attempts', 6);
    $app = App::factory()->create();
    $fn = fnFunction($app, active: true);

    $under = fnInvocation($fn, ['attempts' => 5]);  // claim → 6 == max: not over budget
    $over = fnInvocation($fn, ['attempts' => 6]);   // claim → 7 > 6: over budget

    // `$under` has an active function with no active revision → NO_ACTIVE_REVISION (passed the guard).
    app(FunctionRunner::class)->run($under->id);
    app(FunctionRunner::class)->run($over->id);

    expect($under->fresh()->error_code)->toBe('NO_ACTIVE_REVISION')
        ->and($over->fresh()->error_code)->toBe('RETRY_EXHAUSTED');
});

it('floors max_attempts at 1 so an empty operator override cannot disable execution', function (): void {
    config()->set('mozia.functions.max_attempts', 0); // e.g. MOZIA_FUNCTIONS_MAX_ATTEMPTS= (empty env)
    $app = App::factory()->create();
    $fn = fnFunction($app, active: true);
    $invocation = fnInvocation($fn, ['attempts' => 0]); // claim → 1; must NOT be guarded away

    app(FunctionRunner::class)->run($invocation->id);

    // Reached the execution path (no active revision) instead of being killed by the guard.
    expect($invocation->fresh()->error_code)->toBe('NO_ACTIVE_REVISION')
        ->and($invocation->fresh()->error_code)->not->toBe('RETRY_EXHAUSTED');
});

it('terminalizes only the targeted tenant invocation', function (): void {
    config()->set('mozia.functions.max_attempts', 3);
    $appA = App::factory()->create();
    $appB = App::factory()->create();
    $over = fnInvocation(fnFunction($appA), ['attempts' => 3]);
    $other = fnInvocation(fnFunction($appB), ['attempts' => 0]);

    app(FunctionRunner::class)->run($over->id);

    expect($over->fresh()->status)->toBe(FunctionInvocationStatus::Failed)
        ->and($other->fresh()->status)->toBe(FunctionInvocationStatus::Queued)
        ->and($other->fresh()->attempts)->toBe(0);
});
