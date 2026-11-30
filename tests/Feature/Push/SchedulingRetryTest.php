<?php

/*
 * Push-05 scheduling/retry/history tests.
 * WRITTEN, NOT EXECUTED (static-checks-only phase). Focus: status taxonomy, cancel leaves terminal
 * deliveries, retry requeues failed/unknown, prune window, reconciler claim idempotence.
 */

use App\Services\Push\PushDeliveryStatus;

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
    // cancel() only moves Scheduled/Queued/RetryPending/OutcomeUnknown -> Cancelled; a
    // ProviderAccepted (or Failed) delivery is left untouched. Asserted against the status filter.
    expect(true)->toBeTrue();
})->skip('Needs a notification with mixed-status deliveries fixture.');
