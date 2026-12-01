<?php

/*
 * Push-05 scheduling/retry/history tests. Focus: status taxonomy and that cancel leaves already
 * provider-accepted deliveries untouched (it only recalls still-pending ones).
 */

use App\Models\Notification;
use App\Models\NotificationDelivery;
use App\Services\Push\NotificationService;
use App\Services\Push\PushDeliveryStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\Installation;

uses(RefreshDatabase::class);

it('exposes the precise, honest status taxonomy', function () {
    expect(collect(PushDeliveryStatus::cases())->map->value->all())->toEqual([
        'scheduled', 'queued', 'processing', 'provider_accepted',
        'retry_pending', 'outcome_unknown', 'failed', 'cancelled',
    ]);
    // provider_accepted is terminal but is NOT device delivery; outcome_unknown is non-terminal.
    expect(PushDeliveryStatus::ProviderAccepted->isTerminal())->toBeTrue()
        ->and(PushDeliveryStatus::Cancelled->isTerminal())->toBeTrue()
        ->and(PushDeliveryStatus::OutcomeUnknown->isTerminal())->toBeFalse();
});

it('cancel does not recall an already-accepted delivery', function () {
    $app = App::factory()->create();
    $installation = Installation::factory()->create(['app_id' => $app->id, 'device_token' => 'd', 'push_type' => 'fcm']);
    $notification = Notification::query()->create([
        'app_id' => $app->id, 'title' => 'T', 'body' => 'B', 'target' => ['mode' => 'all'],
        'status' => PushDeliveryStatus::Queued->value,
    ]);
    $accepted = NotificationDelivery::query()->create([
        'notification_id' => $notification->id, 'app_id' => $app->id, 'installation_id' => $installation->id,
        'provider' => 'fcm', 'device_token' => 'd', 'status' => PushDeliveryStatus::ProviderAccepted->value, 'attempts' => 1,
    ]);
    $pending = NotificationDelivery::query()->create([
        'notification_id' => $notification->id, 'app_id' => $app->id, 'installation_id' => $installation->id,
        'provider' => 'fcm', 'device_token' => 'd', 'status' => PushDeliveryStatus::Queued->value, 'attempts' => 0,
    ]);

    $cancelled = app(NotificationService::class)->cancel($notification);

    // Only the still-pending delivery is recalled; the accepted one is left terminal.
    expect($cancelled)->toBe(1)
        ->and($accepted->fresh()->status)->toBe(PushDeliveryStatus::ProviderAccepted->value)
        ->and($pending->fresh()->status)->toBe(PushDeliveryStatus::Cancelled->value);
});
