<?php

use App\Enums\LifecycleHookEvent;
use App\Jobs\SendLifecycleHookDeliveryJob;
use App\Models\LifecycleHook;
use App\Models\LifecycleHookDelivery;
use App\Models\LifecycleHookExecution;
use App\Services\Webhooks\Transport\WebhookTransport;
use App\Services\Webhooks\Transport\WebhookTransportResponse;
use Illuminate\Support\Str;
use Modules\Apps\app\Models\App;
use Tests\Feature\LifecycleHooks\Support\ProgrammableTransport;

uses(Illuminate\Foundation\Testing\RefreshDatabase::class);

beforeEach(function (): void {
    Illuminate\Support\Facades\Artisan::call('migrate', [
        '--path' => dirname(__DIR__, 3).'/database/migrations',
        '--realpath' => true,
    ]);
    config()->set('mozia.lifecycle_hooks.available', true);
    config()->set('mozia.lifecycle_hooks.after.max_attempts', 8);

    $this->transport = new ProgrammableTransport;
    $this->app->instance(WebhookTransport::class, $this->transport);
});

function afterHookDelivery(App $app, LifecycleHook $hook, string $status = 'queued'): LifecycleHookDelivery
{
    return LifecycleHookDelivery::create([
        'hook_id' => $hook->id,
        'app_id' => $app->id,
        'event' => $hook->event,
        'target_url' => $hook->url,
        'record_id' => '42',
        'payload' => json_encode(['app' => (string) $app->id, 'event' => $hook->event, 'record' => ['id' => '42'], 'correlation_id' => (string) Str::uuid()]),
        'correlation_id' => (string) Str::uuid(),
        'status' => $status,
        'attempts' => 0,
        'next_attempt_at' => now(),
    ]);
}

it('delivers an after-hook on 2xx and records a delivered execution', function (): void {
    $app = App::factory()->create();
    $hook = LifecycleHook::factory()->for($app)->event(LifecycleHookEvent::AfterCreate)->create(['url' => 'https://r.test/h']);
    $delivery = afterHookDelivery($app, $hook);
    $this->transport->respondRaw(WebhookTransportResponse::http(200, 'ok'), 'https://r.test/h');

    (new SendLifecycleHookDeliveryJob($delivery->id))->handle($this->transport, app(\App\Services\Webhooks\Signing\WebhookSigner::class));

    $delivery->refresh();
    expect($delivery->status)->toBe('delivered');
    expect($delivery->attempts)->toBe(1);
    expect(LifecycleHookExecution::where('outcome', 'delivered')->where('phase', 'after')->count())->toBe(1);
    // signed with Mozia-Hook headers
    expect($this->transport->calls[0]['headers']['Mozia-Hook-Signature'])->toStartWith('v1=');
});

it('retries on 5xx (retry_pending, not terminal) and schedules next_attempt_at', function (): void {
    $app = App::factory()->create();
    $hook = LifecycleHook::factory()->for($app)->event(LifecycleHookEvent::AfterCreate)->create(['url' => 'https://r.test/h']);
    $delivery = afterHookDelivery($app, $hook);
    $this->transport->respondRaw(WebhookTransportResponse::http(503, 'busy'), 'https://r.test/h');

    (new SendLifecycleHookDeliveryJob($delivery->id))->handle($this->transport, app(\App\Services\Webhooks\Signing\WebhookSigner::class));

    $delivery->refresh();
    expect($delivery->status)->toBe('retry_pending');
    expect($delivery->next_attempt_at)->not->toBeNull();
    expect($delivery->claimed_by)->toBeNull();
});

it('fails permanently on a 4xx misconfiguration', function (): void {
    $app = App::factory()->create();
    $hook = LifecycleHook::factory()->for($app)->event(LifecycleHookEvent::AfterCreate)->create(['url' => 'https://r.test/h']);
    $delivery = afterHookDelivery($app, $hook);
    $this->transport->respondRaw(WebhookTransportResponse::http(404, 'nope'), 'https://r.test/h');

    (new SendLifecycleHookDeliveryJob($delivery->id))->handle($this->transport, app(\App\Services\Webhooks\Signing\WebhookSigner::class));

    expect($delivery->refresh()->status)->toBe('failed');
    expect(LifecycleHookExecution::where('outcome', 'failed')->count())->toBe(1);
});

it('cancels delivery (does not send) when the hook was deactivated after queueing', function (): void {
    $app = App::factory()->create();
    $hook = LifecycleHook::factory()->for($app)->inactive()->event(LifecycleHookEvent::AfterCreate)->create(['url' => 'https://r.test/h']);
    $delivery = afterHookDelivery($app, $hook);

    (new SendLifecycleHookDeliveryJob($delivery->id))->handle($this->transport, app(\App\Services\Webhooks\Signing\WebhookSigner::class));

    expect($delivery->refresh()->status)->toBe('cancelled');
    expect($this->transport->calls)->toBe([]); // never contacted
});

it('is idempotent: a second run of a delivered delivery sends nothing more', function (): void {
    $app = App::factory()->create();
    $hook = LifecycleHook::factory()->for($app)->event(LifecycleHookEvent::AfterCreate)->create(['url' => 'https://r.test/h']);
    $delivery = afterHookDelivery($app, $hook);
    $this->transport->respondRaw(WebhookTransportResponse::http(200, 'ok'), 'https://r.test/h');
    $signer = app(\App\Services\Webhooks\Signing\WebhookSigner::class);

    (new SendLifecycleHookDeliveryJob($delivery->id))->handle($this->transport, $signer);
    (new SendLifecycleHookDeliveryJob($delivery->id))->handle($this->transport, $signer);

    expect(count($this->transport->calls))->toBe(1);
});
