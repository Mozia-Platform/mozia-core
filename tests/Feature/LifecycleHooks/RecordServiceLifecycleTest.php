<?php

use App\Enums\LifecycleHookEvent;
use App\Exceptions\LifecycleHooks\LifecycleHookRejectedException;
use App\Exceptions\LifecycleHooks\LifecycleStaleRecordException;
use App\Models\LifecycleHook;
use App\Models\LifecycleHookDelivery;
use App\Services\LifecycleHooks\AfterHookDispatcher;
use App\Services\LifecycleHooks\HookContext;
use App\Services\Webhooks\Transport\WebhookTransport;
use App\Services\Webhooks\Transport\WebhookTransportResponse;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Services\RecordService;
use Tests\Feature\LifecycleHooks\Support\ProgrammableTransport;

uses(Illuminate\Foundation\Testing\RefreshDatabase::class);

beforeEach(function (): void {
    Illuminate\Support\Facades\Artisan::call('migrate', [
        '--path' => dirname(__DIR__, 3).'/database/migrations',
        '--realpath' => true,
    ]);
    config()->set('mozia.lifecycle_hooks.available', true);
    $this->transport = new ProgrammableTransport;
    $this->app->instance(WebhookTransport::class, $this->transport);
    $this->svc = $this->app->make(RecordService::class);
});

function lhSetup(): array
{
    $app = App::factory()->create();
    $collection = Collection::factory()->for($app)->create([
        'name' => 'items',
        'schema' => ['strict' => false, 'fields' => []],
    ]);

    return [$app, $collection];
}

it('runs before hooks then enqueues after-hook deliveries on create', function (): void {
    [$app, $collection] = lhSetup();
    LifecycleHook::factory()->for($app)->event(LifecycleHookEvent::BeforeCreate)->create(['url' => 'https://b.test/h']);
    LifecycleHook::factory()->for($app)->event(LifecycleHookEvent::AfterCreate)->create(['url' => 'https://a.test/h']);
    $this->transport->respondJson(200, ['decision' => 'allow'], 'https://b.test/h');

    $record = $this->svc->create($app, $collection, ['data' => ['name' => 'widget']]);

    expect($record->id)->not->toBeNull();
    // before hook was called synchronously (exchange)
    expect($this->transport->calls[0]['url'])->toBe('https://b.test/h');
    expect($this->transport->calls[0]['method'])->toBe('exchange');
    // after hook delivery row enqueued (atomic with the write)
    expect(LifecycleHookDelivery::where('app_id', $app->id)->where('event', 'afterCreate')->count())->toBe(1);
});

it('a before-create reject blocks the write entirely (no record, no delivery)', function (): void {
    [$app, $collection] = lhSetup();
    LifecycleHook::factory()->for($app)->event(LifecycleHookEvent::BeforeCreate)->create(['url' => 'https://b.test/h']);
    LifecycleHook::factory()->for($app)->event(LifecycleHookEvent::AfterCreate)->create(['url' => 'https://a.test/h']);
    $this->transport->respondJson(200, ['decision' => 'reject', 'reason' => 'policy'], 'https://b.test/h');

    expect(fn () => $this->svc->create($app, $collection, ['data' => ['name' => 'x']]))
        ->toThrow(LifecycleHookRejectedException::class);

    expect(Record::where('app_id', $app->id)->count())->toBe(0);
    expect(LifecycleHookDelivery::where('app_id', $app->id)->count())->toBe(0);
});

it('a before-create transform is applied to the stored record', function (): void {
    [$app, $collection] = lhSetup();
    LifecycleHook::factory()->for($app)->transforming()->event(LifecycleHookEvent::BeforeCreate)->create(['url' => 'https://b.test/h']);
    $this->transport->respondJson(200, ['decision' => 'allow', 'data' => ['name' => 'CLEAN', 'added' => true]], 'https://b.test/h');

    $record = $this->svc->create($app, $collection, ['data' => ['name' => 'dirty']]);

    expect($record->data['name'])->toBe('CLEAN');
    expect($record->data['added'])->toBeTrue();
});

it('after-hook enqueue is atomic: a rolled-back transaction leaves no delivery', function (): void {
    [$app, $collection] = lhSetup();
    LifecycleHook::factory()->for($app)->event(LifecycleHookEvent::AfterCreate)->create();
    $dispatcher = app(AfterHookDispatcher::class);

    try {
        DB::transaction(function () use ($dispatcher, $app, $collection): void {
            $dispatcher->enqueue($app, $collection, 'create', '99', ['x' => 1], HookContext::fresh());
            throw new RuntimeException('force rollback');
        });
    } catch (RuntimeException) {
    }

    expect(LifecycleHookDelivery::where('app_id', $app->id)->count())->toBe(0);
});

it('refuses a stale update when the record changed after the before-hook saw it (409)', function (): void {
    [$app, $collection] = lhSetup();
    LifecycleHook::factory()->for($app)->event(LifecycleHookEvent::BeforeUpdate)->create(['url' => 'https://b.test/h']);
    $this->transport->defaultResponse(WebhookTransportResponse::http(200, '{"decision":"allow"}'));

    $record = $this->svc->create($app, $collection, ['data' => ['n' => 1]]);
    $stale = Record::find($record->id); // a stale handle

    // Simulate a concurrent commit that advances the record's version after our handle was loaded.
    Record::where('id', $record->id)->update(['updated_at' => now()->addMinutes(5)]);

    expect(fn () => $this->svc->update($stale, ['data' => ['n' => 2]], app: $app, collection: $collection))
        ->toThrow(LifecycleStaleRecordException::class);
});

it('a before-delete reject blocks the deletion (fail-closed)', function (): void {
    [$app, $collection] = lhSetup();
    LifecycleHook::factory()->for($app)->event(LifecycleHookEvent::BeforeDelete)->create(['url' => 'https://b.test/h']);
    $this->transport->defaultResponse(WebhookTransportResponse::http(200, '{"decision":"reject","reason":"locked"}'));
    // create under an allowing default, then switch handled by url-less default above
    $record = $this->svc->create($app, $collection, ['data' => ['n' => 1]]);

    expect(fn () => $this->svc->delete($record->fresh()))->toThrow(LifecycleHookRejectedException::class);
    expect(Record::whereKey($record->id)->exists())->toBeTrue();
});

it('a before-delete allow deletes and enqueues an after-delete delivery', function (): void {
    [$app, $collection] = lhSetup();
    LifecycleHook::factory()->for($app)->event(LifecycleHookEvent::BeforeDelete)->create(['url' => 'https://b.test/h']);
    LifecycleHook::factory()->for($app)->event(LifecycleHookEvent::AfterDelete)->create(['url' => 'https://a.test/h']);
    $this->transport->defaultResponse(WebhookTransportResponse::http(200, '{"decision":"allow"}'));
    $record = $this->svc->create($app, $collection, ['data' => ['n' => 1]]);

    $this->svc->delete($record->fresh());

    expect(Record::whereKey($record->id)->exists())->toBeFalse();
    expect(LifecycleHookDelivery::where('event', 'afterDelete')->count())->toBe(1);
});

it('runs before-update hooks even on an ACL-only update (no data change)', function (): void {
    [$app, $collection] = lhSetup();
    LifecycleHook::factory()->for($app)->event(LifecycleHookEvent::BeforeUpdate)->create(['url' => 'https://b.test/h']);
    $this->transport->defaultResponse(WebhookTransportResponse::http(200, '{"decision":"allow"}'));
    $record = $this->svc->create($app, $collection, ['data' => ['n' => 1]]);

    // An ACL-only update (no 'data' key) must still invoke the before-update hook, which here rejects.
    $this->transport->defaultResponse(WebhookTransportResponse::http(200, '{"decision":"reject","reason":"no"}'));
    expect(fn () => $this->svc->update($record->fresh(), ['acl' => ['read' => ['public' => true]]], app: $app, collection: $collection))
        ->toThrow(LifecycleHookRejectedException::class);
});
