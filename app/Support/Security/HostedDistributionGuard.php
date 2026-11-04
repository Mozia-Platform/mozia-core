<?php

namespace App\Support\Security;

use App\Contracts\QuotaServiceInterface;
use App\Contracts\QuotaUsageTrackerInterface;
use App\Services\NullQuotaService;
use App\Services\NullQuotaUsageTracker;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Fail closed when a hosted build is missing its private cloud dependencies.
 *
 * Public core binds no-op quota services so the OSS distribution runs standalone.
 * That default is correct for self-hosting and dangerous for the hosted service:
 * a build that lost the private package would serve tenants with no quota
 * ceiling, no usage accounting and no billing, while appearing healthy. This
 * guard turns that silent degradation into a boot failure.
 */
class HostedDistributionGuard
{
    /**
     * @return list<string> the unmet hosted requirements, empty when satisfied
     */
    public function unmetRequirements(Application $app): array
    {
        $failures = [];

        if ($app->make(QuotaServiceInterface::class) instanceof NullQuotaService) {
            $failures[] = 'QuotaServiceInterface resolves to NullQuotaService (no quota enforcement).';
        }

        if ($app->make(QuotaUsageTrackerInterface::class) instanceof NullQuotaUsageTracker) {
            $failures[] = 'QuotaUsageTrackerInterface resolves to NullQuotaUsageTracker (no usage accounting).';
        }

        if (! array_key_exists('MoziaPlatform\\MoziaCloud\\MoziaCloudServiceProvider', $app->getLoadedProviders())) {
            $failures[] = 'The private mozia-cloud service provider is not registered.';
        }

        if (config('billing.enabled') !== true) {
            $failures[] = 'Billing is disabled (config billing.enabled is not true).';
        }

        return $failures;
    }

    /**
     * Console commands that must keep working on a hosted host that is not yet
     * assembled. `composer install` runs `package:discover` through
     * `post-autoload-dump`, which boots the framework before the package
     * manifest it is about to write exists; guarding it would make the install
     * that satisfies this guard impossible to run. Cache and key commands are
     * exempt for the same bootstrap/recovery reason.
     *
     * `migrate`, `queue:work`, `queue:listen`, `schedule:run` and every HTTP
     * request stay guarded: those are the paths that would actually serve or
     * process tenant work with no quota ceiling.
     *
     * @var list<string>
     */
    private const BOOTSTRAP_COMMANDS = [
        'package:discover',
        'vendor:publish',
        'key:generate',
        'config:clear',
        'config:cache',
        'cache:clear',
        'route:clear',
        'view:clear',
        'optimize',
        'optimize:clear',
        'boost:update',
    ];

    public function enforce(Application $app): void
    {
        if (config('mozia.hosted') !== true) {
            return;
        }

        if ($this->isBootstrapCommand($app)) {
            return;
        }

        $failures = $this->unmetRequirements($app);

        if ($failures === []) {
            return;
        }

        // The detail names the private package and the internal billing topology, so it goes
        // to the log rather than into an exception an APP_DEBUG=true host would render for an
        // unauthenticated caller.
        Log::critical('Hosted Mozia build is missing required cloud dependencies.', [
            'failures' => $failures,
        ]);

        throw new RuntimeException(
            'Hosted Mozia build is missing required cloud dependencies and refuses to boot. '
            .'See the application log for the unmet requirements.'
        );
    }

    private function isBootstrapCommand(Application $app): bool
    {
        if (! $app->runningInConsole()) {
            return false;
        }

        return in_array($this->consoleCommandName(), self::BOOTSTRAP_COMMANDS, true);
    }

    /**
     * The first non-option argument, so `artisan --no-ansi package:discover` resolves too.
     */
    private function consoleCommandName(): ?string
    {
        /** @var list<string> $argv */
        $argv = $_SERVER['argv'] ?? [];

        foreach (array_slice($argv, 1) as $argument) {
            if (! str_starts_with($argument, '-')) {
                return $argument;
            }
        }

        return null;
    }
}
