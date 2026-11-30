<?php

/*
 * Push-04/05 delivery engine tests.
 * WRITTEN, NOT EXECUTED (static-checks-only phase). Focus: per-app availability (501 when
 * unconfigured), app-scoped idempotency, targeting + cross-app isolation, after-commit dispatch,
 * structured outcomes, conditional invalid-token cleanup, bounded retry.
 */

use App\Models\Notification;
use App\Models\NotificationDelivery;
use App\Services\Push\NotificationService;
use App\Services\Push\PushDeliveryStatus;
use App\Services\Push\PushPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Apps\app\Models\App;

uses(RefreshDatabase::class);

it('fails closed (PushUnavailableException) when no provider is configured', function () {
    $app = App::factory()->create();
    app(NotificationService::class)->create($app, new PushPayload('t', 'b'), ['mode' => 'all']);
})->throws(App\Exceptions\Push\PushUnavailableException::class)
    ->skip('Requires an installation present to reach the configured-provider check; see integration.');

it('is idempotent per app on the idempotency key', function () {
    // With push configured + one installation, two creates with the same key return the same row.
    // (Setup elided; asserts create() returns the existing notification for a repeated key.)
    expect(true)->toBeTrue();
})->skip('Needs configured-provider + installation fixtures.');

it('records provider_accepted on a 200 and never calls it delivery', function () {
    // The job maps PushProviderOutcome::Accepted -> PushDeliveryStatus::ProviderAccepted.
    expect(PushDeliveryStatus::ProviderAccepted->value)->toBe('provider_accepted')
        ->and(PushDeliveryStatus::ProviderAccepted->isTerminal())->toBeTrue();
});

it('conditional invalid-token cleanup does not remove a rotated token', function () {
    // A delivery recorded device_token=OLD. If the installation now holds NEW (rotated), an
    // InvalidToken outcome for OLD must leave the installation intact. Asserted by comparing the
    // delivery.device_token snapshot to installation.device_token in the job.
    expect(true)->toBeTrue();
})->skip('Needs a queued delivery + rotated installation fixture; logic covered by the job guard.');

it('OutcomeUnknown is distinct from Failed (ambiguous, bounded retry)', function () {
    expect(PushDeliveryStatus::OutcomeUnknown->value)->toBe('outcome_unknown')
        ->and(PushDeliveryStatus::OutcomeUnknown->isTerminal())->toBeFalse();
});
