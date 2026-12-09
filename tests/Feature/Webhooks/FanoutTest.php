<?php

use App\Enums\WebhookEventType;
use App\Models\WebhookDelivery;
use App\Models\WebhookEvent;
use App\Models\WebhookSubscription;
use App\Services\Webhooks\Dispatch\WebhookFanoutService;
use App\Services\Webhooks\WebhookDeliveryStatus;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;

uses(Tests\TestCase::class, Illuminate\Foundation\Testing\RefreshDatabase::class);

beforeEach(function (): void {
    // See OutboxCaptureTest: the symlinked vendor roots base_path at the 1.3.0 checkout, so apply
    // the worktree's webhook migrations and set the webhooks config on top of the base schema.
    Illuminate\Support\Facades\Artisan::call('migrate', [
        '--path' => dirname(__DIR__, 3).'/database/migrations',
        '--realpath' => true,
    ]);
    config()->set('mozia.webhooks.available', true);
});

/*
|--------------------------------------------------------------------------
| Fan-out (Agent 1)
|--------------------------------------------------------------------------
|
| One delivery per matching enabled subscription; disabled and soft-deleted subscriptions excluded;
| collection-scoped subscriptions only match their collection; re-runs create no duplicates (unique
| (webhook_event_id, subscription_id)); and an event for app A never reaches an app B subscription.
*/

function fanoutService(): WebhookFanoutService
{
    return new WebhookFanoutService();
}

it('creates one delivery per matching enabled subscription', function (): void {
    $app = App::factory()->create();
    $event = WebhookEvent::factory()->for($app)->type(WebhookEventType::RecordCreated)->create();

    $a = WebhookSubscription::factory()->for($app)->events([WebhookEventType::RecordCreated])->create();
    $b = WebhookSubscription::factory()->for($app)->events([WebhookEventType::RecordCreated])->create();

    $ids = fanoutService()->fanOut($event);

    expect($ids)->toHaveCount(2);
    expect(WebhookDelivery::query()->where('webhook_event_id', $event->id)->count())->toBe(2);
    expect(WebhookDelivery::query()->whereIn('subscription_id', [$a->id, $b->id])->pluck('status')->unique()->all())
        ->toBe([WebhookDeliveryStatus::Queued]);
});

it('excludes a disabled subscription', function (): void {
    $app = App::factory()->create();
    $event = WebhookEvent::factory()->for($app)->type(WebhookEventType::RecordCreated)->create();

    WebhookSubscription::factory()->for($app)->events([WebhookEventType::RecordCreated])->disabled()->create();

    expect(fanoutService()->fanOut($event))->toHaveCount(0);
    expect(WebhookDelivery::query()->where('webhook_event_id', $event->id)->exists())->toBeFalse();
});

it('excludes a soft-deleted subscription', function (): void {
    $app = App::factory()->create();
    $event = WebhookEvent::factory()->for($app)->type(WebhookEventType::RecordCreated)->create();

    $sub = WebhookSubscription::factory()->for($app)->events([WebhookEventType::RecordCreated])->create();
    $sub->delete();

    expect(fanoutService()->fanOut($event))->toHaveCount(0);
    expect(WebhookDelivery::query()->where('webhook_event_id', $event->id)->exists())->toBeFalse();
});

it('excludes a subscription that does not list the event type', function (): void {
    $app = App::factory()->create();
    $event = WebhookEvent::factory()->for($app)->type(WebhookEventType::RecordDeleted)->create();

    WebhookSubscription::factory()->for($app)->events([WebhookEventType::RecordCreated])->create();

    expect(fanoutService()->fanOut($event))->toHaveCount(0);
});

it('matches a collection-scoped subscription only for its collection', function (): void {
    $app = App::factory()->create();
    $collA = Collection::factory()->for($app)->create();
    $collB = Collection::factory()->for($app)->create();

    $sub = WebhookSubscription::factory()->for($app)
        ->events([WebhookEventType::RecordCreated])
        ->forCollection($collA->id)
        ->create();

    $matching = WebhookEvent::factory()->for($app)->type(WebhookEventType::RecordCreated)->forCollection($collA->id)->create();
    $other = WebhookEvent::factory()->for($app)->type(WebhookEventType::RecordCreated)->forCollection($collB->id)->create();

    expect(fanoutService()->fanOut($matching))->toHaveCount(1);
    expect(fanoutService()->fanOut($other))->toHaveCount(0);

    $delivery = WebhookDelivery::query()->where('webhook_event_id', $matching->id)->first();
    expect($delivery->subscription_id)->toBe($sub->id);
});

it('creates no duplicate delivery on a re-run', function (): void {
    $app = App::factory()->create();
    $event = WebhookEvent::factory()->for($app)->type(WebhookEventType::RecordCreated)->create();
    WebhookSubscription::factory()->for($app)->events([WebhookEventType::RecordCreated])->create();

    $first = fanoutService()->fanOut($event);
    $second = fanoutService()->fanOut($event);

    expect($first)->toHaveCount(1);
    expect($second)->toHaveCount(0); // already present; firstOrCreate found it
    expect(WebhookDelivery::query()->where('webhook_event_id', $event->id)->count())->toBe(1);
});

it('never creates a cross-app delivery', function (): void {
    $appA = App::factory()->create();
    $appB = App::factory()->create();

    $event = WebhookEvent::factory()->for($appA)->type(WebhookEventType::RecordCreated)->create();
    // A subscription on a DIFFERENT app, listening for the same type.
    WebhookSubscription::factory()->for($appB)->events([WebhookEventType::RecordCreated])->create();

    expect(fanoutService()->fanOut($event))->toHaveCount(0);
    expect(WebhookDelivery::query()->where('webhook_event_id', $event->id)->exists())->toBeFalse();
});
