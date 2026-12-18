<?php

use App\Models\FunctionInvocation;
use App\Models\LifecycleHookDelivery;
use App\Models\MoziaFunction;
use App\Services\LifecycleHooks\LifecycleHookService;
use App\Services\Webhooks\Transport\WebhookTransport;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Services\RecordService;
use Tests\Feature\LifecycleHooks\Support\ProgrammableTransport;

uses(Illuminate\Foundation\Testing\RefreshDatabase::class);

/**
 * Core 1.6.0 OSS Functions Runtime — M4 lifecycle → function integration. An after-hook whose target is
 * a function enqueues an ASYNC function invocation (trigger=lifecycle_hook) at depth = source depth + 1,
 * decoupled from the write transaction, and creates NO HTTP delivery row. Runs on every engine (no
 * sandbox execution): the queued invocation is asserted directly. Function targets are after-only.
 */
beforeEach(function (): void {
    Illuminate\Support\Facades\Artisan::call('migrate', [
        '--path' => dirname(__DIR__, 3).'/database/migrations', '--realpath' => true,
    ]);
    config()->set('mozia.lifecycle_hooks.available', true);
    config()->set('mozia.functions.available', true);
    config()->set('mozia.functions.max_depth', 3);
    // Keep after-hook workers from firing the invocation during the test tx.
    $this->app->instance(WebhookTransport::class, new ProgrammableTransport);
    $this->svc = $this->app->make(RecordService::class);
});

function ltSetup(): array
{
    $app = App::factory()->create();
    $collection = Collection::factory()->for($app)->create(['name' => 'items', 'schema' => ['strict' => false, 'fields' => []]]);
    $fn = MoziaFunction::query()->create([
        'app_id' => $app->id, 'name' => 'notify', 'runtime' => 'javascript', 'active' => true,
    ]);

    return [$app, $collection, $fn];
}

it('enqueues an async function invocation when an after-create hook targets a function', function (): void {
    [$app, $collection, $fn] = ltSetup();

    app(LifecycleHookService::class)->create($app, [
        'event' => 'afterCreate',
        'target_kind' => 'function',
        'target_function_id' => $fn->id,
        'collection_id' => $collection->id,
    ]);

    $this->svc->create($app, $collection, ['data' => ['name' => 'widget']]);

    $inv = FunctionInvocation::query()->where('function_id', $fn->id)->first();
    expect($inv)->not->toBeNull();
    expect($inv->trigger)->toBe('lifecycle_hook');
    expect((int) $inv->depth)->toBe(1); // source depth 0 + 1
    expect($inv->mode)->toBe('async');
    // A function target creates NO HTTP delivery row.
    expect(LifecycleHookDelivery::query()->where('app_id', $app->id)->count())->toBe(0);
});

it('does not trigger a function when the function is inactive', function (): void {
    [$app, $collection, $fn] = ltSetup();
    $fn->update(['active' => false]);

    app(LifecycleHookService::class)->create($app, [
        'event' => 'afterCreate', 'target_kind' => 'function',
        'target_function_id' => $fn->id, 'collection_id' => $collection->id,
    ]);

    $this->svc->create($app, $collection, ['data' => ['name' => 'x']]);

    expect(FunctionInvocation::query()->where('function_id', $fn->id)->count())->toBe(0);
});

it('rejects a function target on a before event (sync before-hook→function is deferred)', function (): void {
    [$app, $collection, $fn] = ltSetup();

    expect(fn () => app(LifecycleHookService::class)->create($app, [
        'event' => 'beforeCreate', 'target_kind' => 'function',
        'target_function_id' => $fn->id, 'collection_id' => $collection->id,
    ]))->toThrow(InvalidArgumentException::class);
});

it('refuses a function target that belongs to another app', function (): void {
    [$app, $collection] = ltSetup();
    $otherFn = MoziaFunction::query()->create([
        'app_id' => App::factory()->create()->id, 'name' => 'x', 'runtime' => 'javascript', 'active' => true,
    ]);

    expect(fn () => app(LifecycleHookService::class)->create($app, [
        'event' => 'afterCreate', 'target_kind' => 'function',
        'target_function_id' => $otherFn->id, 'collection_id' => $collection->id,
    ]))->toThrow(InvalidArgumentException::class);
});
