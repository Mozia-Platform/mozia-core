<?php

/*
 * Phase 3 — delivery reliability (push). Two guarantees:
 *   1. The persistent attempt limit holds across worker crashes: a worker killed between the fenced
 *      claim and the fenced result write leaves a Processing row the reconciler re-dispatches; the
 *      claim-time guard terminalizes it once attempts exceed MAX_ATTEMPTS — under the claimer's fence,
 *      never the reconciler — recording an UNKNOWN outcome (the abandoned attempt may already have
 *      reached the provider).
 *   2. Exhaustion is genuinely terminal: the old code set the NON-terminal OutcomeUnknown at
 *      exhaustion, which the reconciler then re-dispatched without bound. It now terminalizes.
 * PushService is mocked so no provider is ever contacted.
 */

use App\Jobs\SendPushNotificationJob;
use App\Models\Notification;
use App\Models\NotificationDelivery;
use App\Services\Push\PushDeliveryStatus;
use App\Services\Push\PushResult;
use App\Services\Push\PushService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\Installation;

uses(RefreshDatabase::class);

// Push MAX_ATTEMPTS is the class constant 5.
const PUSH_MAX = 5;

function pushDelivery(array $attrs = [], ?App $app = null): NotificationDelivery
{
    $app ??= App::factory()->create();
    $installation = Installation::factory()->create([
        'app_id' => $app->id, 'device_token' => 'tok', 'device_type' => 'android', 'push_type' => 'fcm',
    ]);
    $notification = Notification::query()->create([
        'app_id' => $app->id, 'title' => 'T', 'body' => 'B', 'target' => ['mode' => 'all'],
        'status' => PushDeliveryStatus::Queued->value,
    ]);

    return NotificationDelivery::query()->create(array_merge([
        'notification_id' => $notification->id, 'app_id' => $app->id, 'installation_id' => $installation->id,
        'provider' => 'fcm', 'device_token' => 'tok', 'status' => PushDeliveryStatus::Queued->value, 'attempts' => 0,
    ], $attrs));
}

it('terminalizes an over-budget claim WITHOUT contacting the provider, outcome unknown', function (): void {
    $delivery = pushDelivery(['attempts' => PUSH_MAX]); // claim → 6 > 5
    $push = Mockery::mock(PushService::class);
    $push->shouldNotReceive('deliver');

    (new SendPushNotificationJob($delivery->id))->handle($push);

    $fresh = $delivery->fresh();
    expect($fresh->status)->toBe(PushDeliveryStatus::Failed->value)
        ->and($fresh->last_error_code)->toBe('retry_exhausted_outcome_unknown')
        ->and($fresh->attempts)->toBe(PUSH_MAX + 1)
        ->and($fresh->claimed_by)->toBeNull();
});

it('makes an exhausted ambiguous (Unknown) result TERMINAL (not the re-dispatchable OutcomeUnknown)', function (): void {
    $delivery = pushDelivery(['attempts' => PUSH_MAX - 1]); // claim → 5 == MAX
    $push = Mockery::mock(PushService::class);
    $push->shouldReceive('deliver')->once()->andReturn(PushResult::unknown('ambiguous_timeout'));

    (new SendPushNotificationJob($delivery->id))->handle($push);

    $fresh = $delivery->fresh();
    $status = PushDeliveryStatus::tryFrom($fresh->status);
    expect($fresh->status)->toBe(PushDeliveryStatus::Failed->value)
        ->and($status->isTerminal())->toBeTrue()
        ->and($fresh->last_error_code)->toBe('retry_exhausted_outcome_unknown');
});

it('records a CONFIRMED failure when exhausted on a definite retryable result', function (): void {
    $delivery = pushDelivery(['attempts' => PUSH_MAX - 1]); // claim → 5 == MAX
    $push = Mockery::mock(PushService::class);
    $push->shouldReceive('deliver')->once()->andReturn(PushResult::retryable(503, 'server_error'));

    (new SendPushNotificationJob($delivery->id))->handle($push);

    $fresh = $delivery->fresh();
    expect($fresh->status)->toBe(PushDeliveryStatus::Failed->value)
        ->and($fresh->last_error_code)->toBe('server_error'); // confirmed, distinct from unknown
});

it('still keeps an UNDER-budget ambiguous result as the non-terminal OutcomeUnknown with a retry', function (): void {
    $delivery = pushDelivery(['attempts' => 0]); // claim → 1, well under MAX
    $push = Mockery::mock(PushService::class);
    $push->shouldReceive('deliver')->once()->andReturn(PushResult::unknown('ambiguous'));

    (new SendPushNotificationJob($delivery->id))->handle($push);

    $fresh = $delivery->fresh();
    expect($fresh->status)->toBe(PushDeliveryStatus::OutcomeUnknown->value)
        ->and(PushDeliveryStatus::OutcomeUnknown->isTerminal())->toBeFalse()
        ->and($fresh->next_attempt_at)->not->toBeNull();
});

it('bounds a crash-before-record loop to MAX executions, then self-heals to a terminal unknown', function (): void {
    $delivery = pushDelivery();
    $push = Mockery::mock(PushService::class);
    // The provider is contacted exactly MAX times; each "crashes" the worker before it records.
    $push->shouldReceive('deliver')->times(PUSH_MAX)->andThrow(new RuntimeException('worker crash'));

    for ($i = 1; $i <= PUSH_MAX; $i++) {
        try {
            (new SendPushNotificationJob($delivery->id))->handle($push);
        } catch (RuntimeException) {
        }
        $fresh = NotificationDelivery::query()->find($delivery->id);
        expect($fresh->status)->toBe(PushDeliveryStatus::Processing->value)
            ->and($fresh->attempts)->toBe($i);
        NotificationDelivery::query()->whereKey($delivery->id)->update(['claimed_at' => now()->subSeconds(1000)]);
    }

    // Over budget now (MAX → MAX+1): guard terminalizes without a (MAX+1)-th provider call.
    (new SendPushNotificationJob($delivery->id))->handle($push);

    $fresh = $delivery->fresh();
    expect($fresh->status)->toBe(PushDeliveryStatus::Failed->value)
        ->and($fresh->last_error_code)->toBe('retry_exhausted_outcome_unknown')
        ->and($fresh->attempts)->toBe(PUSH_MAX + 1);
});

it('terminalizes only the targeted tenant row', function (): void {
    $over = pushDelivery(['attempts' => PUSH_MAX]);
    $other = pushDelivery(['attempts' => 0]);
    $push = Mockery::mock(PushService::class);
    $push->shouldNotReceive('deliver');

    (new SendPushNotificationJob($over->id))->handle($push);

    expect($over->fresh()->status)->toBe(PushDeliveryStatus::Failed->value)
        ->and($other->fresh()->status)->toBe(PushDeliveryStatus::Queued->value);
});
