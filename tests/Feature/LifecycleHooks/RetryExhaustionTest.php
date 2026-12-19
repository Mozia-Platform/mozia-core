<?php

/*
 * Phase 3 — delivery reliability (after lifecycle hooks). Same persistent attempt limit across worker
 * crashes as webhooks: a worker killed between the fenced claim and the fenced result write leaves a
 * Processing row the reconciler re-dispatches. The claim-time guard terminalizes it once attempts
 * exceed the budget — under the claimer's fence, never the reconciler — recording an UNKNOWN outcome
 * (the abandoned attempt may already have sent the request) plus an audit execution row. A fake
 * transport is injected so NO real HTTP is sent.
 */

use App\Enums\LifecycleHookEvent;
use App\Jobs\SendLifecycleHookDeliveryJob;
use App\Models\LifecycleHook;
use App\Models\LifecycleHookDelivery;
use App\Models\LifecycleHookExecution;
use App\Services\Webhooks\Signing\WebhookSigner;
use App\Services\Webhooks\Transport\WebhookTransport;
use App\Services\Webhooks\Transport\WebhookTransportResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\Apps\app\Models\App;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Illuminate\Support\Facades\Artisan::call('migrate', [
        '--path' => dirname(__DIR__, 3).'/database/migrations',
        '--realpath' => true,
    ]);
    config()->set('mozia.lifecycle_hooks.available', true);
    config()->set('mozia.lifecycle_hooks.after.max_attempts', 8);
});

class CountingLifecycleTransport implements WebhookTransport
{
    public int $calls = 0;

    public function __construct(private WebhookTransportResponse $response, private bool $throw = false) {}

    public function send(string $url, string $rawBody, array $headers, int $connectTimeout, int $timeout, int $maxResponseBytes): WebhookTransportResponse
    {
        $this->calls++;
        if ($this->throw) {
            throw new RuntimeException('simulated worker crash mid-send');
        }

        return $this->response;
    }

    public function exchange(string $url, string $rawBody, array $headers, int $connectTimeout, int $timeout, int $maxResponseBytes): WebhookTransportResponse
    {
        return $this->send($url, $rawBody, $headers, $connectTimeout, $timeout, $maxResponseBytes);
    }

    public function assertDestinationAllowed(string $url): void {}
}

function lhDelivery(array $attrs = [], ?App $app = null, ?LifecycleHook $hook = null): LifecycleHookDelivery
{
    $app ??= App::factory()->create();
    $hook ??= LifecycleHook::factory()->for($app)->event(LifecycleHookEvent::AfterCreate)->create(['url' => 'https://r.test/h']);

    return LifecycleHookDelivery::create(array_merge([
        'hook_id' => $hook->id,
        'app_id' => $app->id,
        'event' => $hook->event,
        'target_url' => $hook->url,
        'record_id' => '42',
        'payload' => json_encode(['app' => (string) $app->id, 'event' => $hook->event, 'record' => ['id' => '42']]),
        'correlation_id' => (string) Str::uuid(),
        'status' => LifecycleHookDelivery::STATUS_QUEUED,
        'attempts' => 0,
        'next_attempt_at' => now(),
    ], $attrs));
}

function runLh(int $id, CountingLifecycleTransport $transport): void
{
    (new SendLifecycleHookDeliveryJob($id))->handle($transport, app(WebhookSigner::class));
}

it('terminalizes an over-budget claim WITHOUT sending, recording an unknown outcome + audit row', function (): void {
    config()->set('mozia.lifecycle_hooks.after.max_attempts', 3);
    $delivery = lhDelivery(['attempts' => 3]); // claim → 4 > 3
    $transport = new CountingLifecycleTransport(WebhookTransportResponse::http(200, 'ok'));

    runLh($delivery->id, $transport);

    $fresh = $delivery->refresh();
    expect($transport->calls)->toBe(0)
        ->and($fresh->status)->toBe(LifecycleHookDelivery::STATUS_FAILED)
        ->and($fresh->last_error_code)->toBe('retry_exhausted_outcome_unknown')
        ->and($fresh->attempts)->toBe(4)
        ->and($fresh->claimed_by)->toBeNull();
    expect(LifecycleHookExecution::query()
        ->where('outcome', 'failed')
        ->where('error_reason', 'retry_exhausted_outcome_unknown')
        ->count())->toBe(1);
});

it('still sends the final allowed attempt and can deliver', function (): void {
    config()->set('mozia.lifecycle_hooks.after.max_attempts', 3);
    $delivery = lhDelivery(['attempts' => 2]); // claim → 3 == max
    $transport = new CountingLifecycleTransport(WebhookTransportResponse::http(200, 'ok'));

    runLh($delivery->id, $transport);

    expect($transport->calls)->toBe(1)
        ->and($delivery->refresh()->status)->toBe(LifecycleHookDelivery::STATUS_DELIVERED);
});

it('records a CONFIRMED failure (not unknown) when the final attempt gets a definite retryable response', function (): void {
    config()->set('mozia.lifecycle_hooks.after.max_attempts', 3);
    $delivery = lhDelivery(['attempts' => 2]);
    $transport = new CountingLifecycleTransport(WebhookTransportResponse::http(503, ''));

    runLh($delivery->id, $transport);

    $fresh = $delivery->refresh();
    expect($transport->calls)->toBe(1)
        ->and($fresh->status)->toBe(LifecycleHookDelivery::STATUS_FAILED)
        ->and($fresh->last_error_code)->toBe('http_503');
});

it('bounds a crash-before-record loop to max executions, then self-heals to a terminal unknown', function (): void {
    config()->set('mozia.lifecycle_hooks.after.max_attempts', 3);
    $delivery = lhDelivery();
    $crashing = new CountingLifecycleTransport(WebhookTransportResponse::http(200, 'ok'), throw: true);

    for ($i = 1; $i <= 3; $i++) {
        try {
            runLh($delivery->id, $crashing);
        } catch (RuntimeException) {
        }
        $fresh = LifecycleHookDelivery::query()->find($delivery->id);
        expect($fresh->status)->toBe(LifecycleHookDelivery::STATUS_PROCESSING)
            ->and($fresh->attempts)->toBe($i);
        LifecycleHookDelivery::query()->whereKey($delivery->id)->update(['claimed_at' => now()->subSeconds(1000)]);
    }

    runLh($delivery->id, $crashing); // over budget → guard terminalizes, no 4th send

    $fresh = $delivery->refresh();
    expect($crashing->calls)->toBe(3)
        ->and($fresh->status)->toBe(LifecycleHookDelivery::STATUS_FAILED)
        ->and($fresh->last_error_code)->toBe('retry_exhausted_outcome_unknown')
        ->and($fresh->attempts)->toBe(4);
});

it('terminalizes only the targeted tenant row', function (): void {
    config()->set('mozia.lifecycle_hooks.after.max_attempts', 3);
    $over = lhDelivery(['attempts' => 3]);
    $other = lhDelivery(['attempts' => 0]);

    runLh($over->id, new CountingLifecycleTransport(WebhookTransportResponse::http(200, 'ok')));

    expect($over->refresh()->status)->toBe(LifecycleHookDelivery::STATUS_FAILED)
        ->and($other->refresh()->status)->toBe(LifecycleHookDelivery::STATUS_QUEUED);
});
