<?php

use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(TestCase::class);

/*
 * scripts/stripe-rehearsal.sh is deliberately NOT part of public core: it drives the
 * private Cloud billing routes and the subscriptions table, so OPS-02 kept it out of
 * this repository and it now lives in the private operations repository. It is still
 * present on a developer machine that has it checked out locally, which is why this
 * test passed there while failing on a clean CI checkout.
 *
 * The test is kept rather than deleted so it still guards the script wherever it is
 * present, and skips honestly where it is not.
 */
it('has valid shell syntax and exposes guided stripe rehearsal commands', function (): void {
    $process = new Process(['sh', '-n', 'scripts/stripe-rehearsal.sh'], base_path());
    $process->run();

    expect($process->isSuccessful())->toBeTrue();

    $script = file_get_contents(base_path('scripts/stripe-rehearsal.sh'));

    expect($script)->toContain(
        'scenario1',
        'scenario1-verify',
        'scenario2-verify',
        'scenario3-verify',
        'scenario4',
        'scenario4-verify',
        'scenario5-verify',
        'scenario6-verify',
        'scenario7-verify',
        'cleanup',
        'verify-subscription',
        'verify-period-advanced',
        'Manual step required:'
    );
})->skip(
    fn (): bool => ! file_exists(base_path('scripts/stripe-rehearsal.sh')),
    'scripts/stripe-rehearsal.sh is not part of public core; it ships with the private operations repository.',
);
