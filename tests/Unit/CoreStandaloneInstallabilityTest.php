<?php

use App\Contracts\QuotaServiceInterface;
use App\Contracts\QuotaUsageTrackerInterface;
use App\Services\NullQuotaService;
use App\Services\NullQuotaUsageTracker;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

uses(TestCase::class);

function coreComposerManifest(): array
{
    return json_decode(file_get_contents(base_path('composer.json')), true, flags: JSON_THROW_ON_ERROR);
}

function coreComposerLock(): array
{
    return json_decode(file_get_contents(base_path('composer.lock')), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * These assertions describe the public core distribution. A composed private
 * distribution deliberately adds the cloud package on top of core, so they are
 * skipped there instead of reported as core packaging regressions.
 */
function coreIsStandaloneInstallation(): bool
{
    $installed = base_path('vendor/composer/installed.json');

    if (! file_exists($installed)) {
        return true;
    }

    return ! str_contains(file_get_contents($installed), 'mozia-platform/mozia-cloud');
}

it('does not require any private package', function (): void {
    if (! coreIsStandaloneInstallation()) {
        test()->markTestSkipped('Composed private distribution: core packaging assertions apply to the public core only.');
    }

    $manifest = coreComposerManifest();
    $requirements = array_merge($manifest['require'] ?? [], $manifest['require-dev'] ?? []);

    foreach (array_keys($requirements) as $package) {
        expect($package)->not->toContain('mozia-cloud');
    }
});

it('declares no repository outside the public core checkout', function (): void {
    if (! coreIsStandaloneInstallation()) {
        test()->markTestSkipped('Composed private distribution: core packaging assertions apply to the public core only.');
    }

    $repositories = coreComposerManifest()['repositories'] ?? [];

    $siblingRepositories = collect($repositories)->filter(
        fn (array $repository): bool => ($repository['type'] ?? null) === 'path'
            || str_contains($repository['url'] ?? '', 'MoziaPackages')
    );

    expect($siblingRepositories)->toBeEmpty();
});

it('locks no private or cloud-only package', function (): void {
    if (! coreIsStandaloneInstallation()) {
        test()->markTestSkipped('Composed private distribution: core packaging assertions apply to the public core only.');
    }

    $lock = coreComposerLock();
    $locked = collect($lock['packages'] ?? [])
        ->merge($lock['packages-dev'] ?? [])
        ->pluck('name');

    expect($locked)->not->toContain('mozia-platform/mozia-cloud')
        ->and($locked)->not->toContain('stripe/stripe-php');
});

it('keeps core source free of cloud namespace references', function (): void {
    $directories = ['app', 'Modules', 'bootstrap', 'config', 'database', 'plugins', 'routes', 'tests'];
    $cloudNamespace = 'MoziaPlatform'.'\\MoziaCloud';
    $siblingDirectory = 'Mozia'.'Packages';
    $offenders = [];

    foreach ($directories as $directory) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(base_path($directory), FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            if ($file->getPathname() === __FILE__) {
                continue;
            }

            $contents = file_get_contents($file->getPathname());

            if (str_contains($contents, $cloudNamespace) || str_contains($contents, $siblingDirectory)) {
                $offenders[] = str_replace(base_path().'/', '', $file->getPathname());
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('binds quota contracts to the null implementations by default', function (): void {
    if (! coreIsStandaloneInstallation()) {
        test()->markTestSkipped('Composed private distribution: core packaging assertions apply to the public core only.');
    }

    expect(app(QuotaServiceInterface::class))->toBeInstanceOf(NullQuotaService::class)
        ->and(app(QuotaUsageTrackerInterface::class))->toBeInstanceOf(NullQuotaUsageTracker::class);
});

it('ships a billing configuration stub that is disabled by default', function (): void {
    if (! coreIsStandaloneInstallation()) {
        test()->markTestSkipped('Composed private distribution: core packaging assertions apply to the public core only.');
    }

    expect(config('billing.enabled'))->toBeFalse()
        ->and(config('billing.stripe_secret'))->toBeNull();
});

it('registers no cloud route in a standalone core installation', function (): void {
    if (! coreIsStandaloneInstallation()) {
        test()->markTestSkipped('Composed private distribution: core packaging assertions apply to the public core only.');
    }

    $names = collect(Route::getRoutes()->getRoutes())
        ->map(fn ($route) => $route->getName())
        ->filter()
        ->values();

    expect($names)->not->toContain('api.webhooks.stripe')
        ->and($names->filter(fn (string $name): bool => str_starts_with($name, 'api.billing.')))->toBeEmpty();
});
