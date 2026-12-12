<?php

use App\Enums\WebhookEventType;
use App\Models\WebhookDelivery;
use App\Models\WebhookEvent;
use App\Models\WebhookSubscription;
use App\Services\Webhooks\WebhookDeliveryStatus;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Modules\Apps\app\Models\App;

uses(Illuminate\Foundation\Testing\RefreshDatabase::class);

beforeEach(function (): void {
    // See OutboxCaptureTest: the symlinked vendor roots base_path at the 1.3.0 checkout, so apply
    // the worktree's webhook migrations and set the webhooks config on top of the base schema.
    Illuminate\Support\Facades\Artisan::call('migrate', [
        '--path' => dirname(__DIR__, 3).'/database/migrations',
        '--realpath' => true,
    ]);
    config()->set('mozia.webhooks.available', true);

    // Console command auto-discovery scans the base_path (the 1.3.0 checkout), so register this
    // worktree's command explicitly for the Artisan::call() cases below.
    app(Illuminate\Contracts\Console\Kernel::class)
        ->registerCommand(app(\App\Console\Commands\WebhookDispatchDueCommand::class));
});

/*
|--------------------------------------------------------------------------
| Dispatch claim + reconciler (Agent 1)
|--------------------------------------------------------------------------
|
| The outbox claim is a portable affected-rows CAS: two concurrent claims on the same row, exactly
| one wins. The reconciler re-dispatches due deliveries and recovers abandoned (stale-claimed)
| Processing rows. Job-dispatch assertions depend on Agent 2's SendWebhookDeliveryJob, so those
| cases are skipped (not failed) when that class is not yet present in the worktree.
*/

/** The affected-rows CAS the command uses to claim one undispatched outbox row. */
function claimOutbox(int $id, string $token, Carbon\CarbonInterface $staleBefore): int
{
    return WebhookEvent::query()
        ->whereKey($id)
        ->whereNull('dispatched_at')
        ->where(function ($q) use ($staleBefore): void {
            $q->whereNull('claimed_at')->orWhere('claimed_at', '<=', $staleBefore);
        })
        ->update(['claimed_at' => now(), 'claimed_by' => $token]);
}

it('lets exactly one of two concurrent claims win the same outbox row', function (): void {
    $app = App::factory()->create();
    $event = WebhookEvent::factory()->for($app)->create(); // dispatched_at null, claimed_at null
    $staleBefore = now()->subSeconds(300);

    $first = claimOutbox($event->id, 'worker-a', $staleBefore);
    $second = claimOutbox($event->id, 'worker-b', $staleBefore);

    expect($first)->toBe(1);  // worker-a claimed it
    expect($second)->toBe(0); // worker-b sees it already owned → no-op

    expect($event->fresh()->claimed_by)->toBe('worker-a');
});

it('re-claims an abandoned (stale-claimed) outbox row but not a freshly claimed one', function (): void {
    $app = App::factory()->create();

    $fresh = WebhookEvent::factory()->for($app)->create(['claimed_at' => now(), 'claimed_by' => 'alive']);
    $abandoned = WebhookEvent::factory()->for($app)->create(['claimed_at' => now()->subSeconds(600), 'claimed_by' => 'dead']);

    $staleBefore = now()->subSeconds(300);

    expect(claimOutbox($fresh->id, 'worker', $staleBefore))->toBe(0);     // still owned
    expect(claimOutbox($abandoned->id, 'worker', $staleBefore))->toBe(1); // reclaimed
});

it('fans out claimed events, stamps dispatched_at and enqueues one job per new delivery', function (): void {
    Bus::fake();
    $app = App::factory()->create();
    $event = WebhookEvent::factory()->for($app)->type(WebhookEventType::RecordCreated)->create();
    WebhookSubscription::factory()->for($app)->events([WebhookEventType::RecordCreated])->create();

    Artisan::call('mozia:webhook-dispatch');

    expect($event->fresh()->dispatched_at)->not->toBeNull();
    expect(WebhookDelivery::query()->where('webhook_event_id', $event->id)->count())->toBe(1);

    $delivery = WebhookDelivery::query()->where('webhook_event_id', $event->id)->first();
    Bus::assertDispatched(\App\Jobs\SendWebhookDeliveryJob::class, fn ($job) => (int) $job->deliveryId === (int) $delivery->id);
})->skip(! class_exists(\App\Jobs\SendWebhookDeliveryJob::class), 'requires Agent 2 SendWebhookDeliveryJob');

it('does not re-fan an already dispatched event', function (): void {
    Bus::fake();
    $app = App::factory()->create();
    $event = WebhookEvent::factory()->for($app)->type(WebhookEventType::RecordCreated)->dispatched()->create();
    WebhookSubscription::factory()->for($app)->events([WebhookEventType::RecordCreated])->create();

    Artisan::call('mozia:webhook-dispatch');

    expect(WebhookDelivery::query()->where('webhook_event_id', $event->id)->exists())->toBeFalse();
});

it('re-dispatches an abandoned (stale-claimed) processing delivery', function (): void {
    Bus::fake();
    $app = App::factory()->create();
    $event = WebhookEvent::factory()->for($app)->dispatched()->create();
    $sub = WebhookSubscription::factory()->for($app)->create();

    $delivery = WebhookDelivery::factory()
        ->for($event, 'event')->for($sub, 'subscription')->for($app)
        ->staleClaimed(600)
        ->create();

    Artisan::call('mozia:webhook-dispatch', ['--stale' => 300]);

    Bus::assertDispatched(\App\Jobs\SendWebhookDeliveryJob::class, fn ($job) => (int) $job->deliveryId === (int) $delivery->id);
})->skip(! class_exists(\App\Jobs\SendWebhookDeliveryJob::class), 'requires Agent 2 SendWebhookDeliveryJob');

it('re-dispatches a due queued delivery and skips one scheduled for the future', function (): void {
    Bus::fake();
    $app = App::factory()->create();
    $event = WebhookEvent::factory()->for($app)->dispatched()->create();
    $sub = WebhookSubscription::factory()->for($app)->create();

    // Two deliveries to the same subscription for DISTINCT events (the unique
    // (webhook_event_id, subscription_id) allows one delivery per event per subscription).
    $event2 = WebhookEvent::factory()->for($app)->dispatched()->create();
    $due = WebhookDelivery::factory()->for($event, 'event')->for($sub, 'subscription')->for($app)
        ->status(WebhookDeliveryStatus::RetryPending)->create(['next_attempt_at' => now()->subMinute()]);
    $future = WebhookDelivery::factory()->for($event2, 'event')->for($sub, 'subscription')->for($app)
        ->status(WebhookDeliveryStatus::RetryPending)->create(['next_attempt_at' => now()->addHour()]);

    Artisan::call('mozia:webhook-dispatch');

    Bus::assertDispatched(\App\Jobs\SendWebhookDeliveryJob::class, fn ($job) => (int) $job->deliveryId === (int) $due->id);
    Bus::assertNotDispatched(\App\Jobs\SendWebhookDeliveryJob::class, fn ($job) => (int) $job->deliveryId === (int) $future->id);
})->skip(! class_exists(\App\Jobs\SendWebhookDeliveryJob::class), 'requires Agent 2 SendWebhookDeliveryJob');
