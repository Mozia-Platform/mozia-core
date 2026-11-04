<?php

use App\Contracts\QuotaServiceInterface;
use App\Contracts\QuotaUsageTrackerInterface;
use App\Services\NullQuotaService;
use App\Services\NullQuotaUsageTracker;
use App\Support\Security\HostedDistributionGuard;

/**
 * The first three cases describe the PUBLIC CORE distribution, where the quota
 * contracts bind to the null implementations. A composed private distribution
 * deliberately binds the real cloud services, so they are skipped there rather
 * than reported as regressions.
 */
function hostedGuardCoreIsStandalone(): bool
{
    $installed = base_path('vendor/composer/installed.json');

    if (! file_exists($installed)) {
        return true;
    }

    return ! str_contains(file_get_contents($installed), 'mozia-platform/mozia-cloud');
}

test('self-hosted builds boot with the null quota services', function (): void {
    if (! hostedGuardCoreIsStandalone()) {
        test()->markTestSkipped('Composed private distribution: these assertions describe the public core.');
    }

    config()->set('mozia.hosted', false);

    expect(fn () => app(HostedDistributionGuard::class)->enforce(app()))->not->toThrow(RuntimeException::class)
        ->and(app(QuotaServiceInterface::class))->toBeInstanceOf(NullQuotaService::class)
        ->and(app(QuotaUsageTrackerInterface::class))->toBeInstanceOf(NullQuotaUsageTracker::class);
});

test('hosted builds refuse to boot without the private cloud package', function (): void {
    if (! hostedGuardCoreIsStandalone()) {
        test()->markTestSkipped('Composed private distribution: these assertions describe the public core.');
    }

    config()->set('mozia.hosted', true);

    expect(fn () => app(HostedDistributionGuard::class)->enforce(app()))
        ->toThrow(RuntimeException::class, 'refuses to boot');
});

test('hosted guard names every unmet requirement', function (): void {
    if (! hostedGuardCoreIsStandalone()) {
        test()->markTestSkipped('Composed private distribution: these assertions describe the public core.');
    }

    config()->set('mozia.hosted', true);
    config()->set('billing.enabled', false);

    $failures = app(HostedDistributionGuard::class)->unmetRequirements(app());

    expect($failures)->toHaveCount(4)
        ->and(implode(' ', $failures))->toContain('NullQuotaService')
        ->and(implode(' ', $failures))->toContain('NullQuotaUsageTracker')
        ->and(implode(' ', $failures))->toContain('mozia-cloud service provider')
        ->and(implode(' ', $failures))->toContain('Billing is disabled');
});

test('hosted guard passes once real quota bindings and billing are present', function (): void {
    config()->set('mozia.hosted', true);
    config()->set('billing.enabled', true);

    // Stand in for the private package: real (non-null) implementations plus a registered provider.
    app()->instance(QuotaServiceInterface::class, new class implements QuotaServiceInterface
    {
        public function checkQuota(\Modules\Apps\app\Models\App $app, string $operation): ?array
        {
            return null;
        }

        public function checkStorageQuotaForUpload(\Modules\Apps\app\Models\App $app, int $incomingBytes): ?array
        {
            return null;
        }

        public function forgetStorageUsage(\Modules\Apps\app\Models\App $app): void {}

        public function reserveStorage(\Modules\Apps\app\Models\App $app, int $bytes, string $token): ?array
        {
            return null;
        }

        public function commitStorageReservation(\Modules\Apps\app\Models\App $app, string $token): void {}

        public function releaseStorageReservation(\Modules\Apps\app\Models\App $app, string $token): void {}

        public function guardRecordCreation(\Modules\Apps\app\Models\App $app): ?array
        {
            return null;
        }
    });

    app()->instance(QuotaUsageTrackerInterface::class, new class implements QuotaUsageTrackerInterface
    {
        public function incrementRequestCount(\Modules\Apps\app\Models\App $app): void {}

        public function incrementRecordWriteCount(\Modules\Apps\app\Models\App $app, int $count = 1): void {}

        public function incrementStorageUsage(\Modules\Apps\app\Models\App $app, int $bytes, int $filesUploaded = 1): void {}
    });

    $failures = app(HostedDistributionGuard::class)->unmetRequirements(app());

    // Real bindings and billing satisfy their checks. Whether the provider entry remains
    // depends on the installation: absent in public core, satisfied in a composed distribution.
    $remaining = implode(' ', $failures);

    expect($remaining)->not->toContain('QuotaServiceInterface')
        ->and($remaining)->not->toContain('QuotaUsageTrackerInterface')
        ->and($remaining)->not->toContain('Billing is disabled')
        ->and($failures)->toBe(array_values(array_filter(
            $failures,
            fn (string $failure): bool => str_contains($failure, 'service provider is not registered'),
        )));
});

test('bootstrap commands stay runnable so a hosted host can assemble itself', function (): void {
    // composer install runs package:discover via post-autoload-dump, before the package
    // manifest naming the cloud provider exists. Guarding it would make the install that
    // satisfies the guard impossible to run.
    config()->set('mozia.hosted', true);

    $original = $_SERVER['argv'] ?? [];

    try {
        $_SERVER['argv'] = ['artisan', '--no-ansi', 'package:discover'];

        expect(fn () => app(HostedDistributionGuard::class)->enforce(app()))
            ->not->toThrow(RuntimeException::class);
    } finally {
        $_SERVER['argv'] = $original;
    }
});

test('work-serving commands stay guarded', function (): void {
    if (! hostedGuardCoreIsStandalone()) {
        test()->markTestSkipped('Composed private distribution: these assertions describe the public core.');
    }

    config()->set('mozia.hosted', true);

    $original = $_SERVER['argv'] ?? [];

    try {
        foreach ([['artisan', 'queue:work'], ['artisan', 'migrate'], ['artisan', 'schedule:run']] as $argv) {
            $_SERVER['argv'] = $argv;

            expect(fn () => app(HostedDistributionGuard::class)->enforce(app()))
                ->toThrow(RuntimeException::class, 'refuses to boot');
        }
    } finally {
        $_SERVER['argv'] = $original;
    }
});

test('the boot failure does not name the private package or billing topology', function (): void {
    if (! hostedGuardCoreIsStandalone()) {
        test()->markTestSkipped('Composed private distribution: these assertions describe the public core.');
    }

    config()->set('mozia.hosted', true);

    $original = $_SERVER['argv'] ?? [];
    $_SERVER['argv'] = ['artisan', 'route:list'];

    try {
        app(HostedDistributionGuard::class)->enforce(app());
        $this->fail('The hosted guard should have refused to boot.');
    } catch (RuntimeException $e) {
        // APP_DEBUG=true renders this to an unauthenticated caller; detail belongs in the log.
        expect($e->getMessage())->not->toContain('mozia-cloud')
            ->and($e->getMessage())->not->toContain('NullQuotaService')
            ->and($e->getMessage())->not->toContain('billing')
            ->and($e->getMessage())->toContain('See the application log');
    } finally {
        $_SERVER['argv'] = $original;
    }
});
