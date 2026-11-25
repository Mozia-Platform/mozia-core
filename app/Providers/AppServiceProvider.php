<?php

namespace App\Providers;

use App\Contracts\QuotaServiceInterface;
use App\Contracts\QuotaUsageTrackerInterface;
use App\Events\CollectionCreated;
use App\Events\MoziaEvent;
use App\Events\RecordCreated;
use App\Events\RecordDeleted;
use App\Events\RecordUpdated;
use App\Listeners\CreateCollectionPartition;
use App\Listeners\InvalidateRecordCache;
use App\Listeners\RecordVersionHistory;
use App\Listeners\TrackEventAnalytics;
use App\Models\User;
use App\Realtime\RealtimeEventBroadcaster;
use App\Services\NullQuotaService;
use App\Services\NullQuotaUsageTracker;
use App\Support\Plugins\PluginManager;
use App\Support\PrincipalDTO;
use App\Support\Security\AppKeyCapabilityRegistry;
use App\Support\Security\CliTokens;
use App\Support\Security\HostedDistributionGuard;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(PluginManager::class);

        // Bind quota interfaces to null implementations when mozia-cloud has not already bound them.
        if (! $this->app->bound(QuotaServiceInterface::class)) {
            $this->app->singleton(QuotaServiceInterface::class, NullQuotaService::class);
        }
        if (! $this->app->bound(QuotaUsageTrackerInterface::class)) {
            $this->app->singleton(QuotaUsageTrackerInterface::class, NullQuotaUsageTracker::class);
        }

        $this->configureRouteParameterPatterns();
    }

    /**
     * Route parameters bound to models by their bigint primary key.
     *
     * Implicit binding runs `where id = ?` with whatever the URL held. PostgreSQL rejects
     * a non-numeric string for a bigint column (22P02) and a number outside bigint (22003),
     * and both escaped as a code-less 500. Constrained here, such a segment matches no
     * route and gets the same 404 NOT_FOUND as an id that does not exist. Apps are not
     * addressed by slug: binding resolved `{app}` by id before any middleware could.
     *
     * 18 digits stay below the bigint maximum (9223372036854775807); an id sequence
     * never reaches 19 digits. `{name}` (cloud functions) and `{pluginId}` are strings
     * and are deliberately not listed.
     *
     * This runs in register() because module route providers load their routes while
     * they boot, before this provider's boot(); a pattern only applies to routes
     * registered after it is set.
     */
    protected function configureRouteParameterPatterns(): void
    {
        $parameters = [
            'app', 'collection', 'record', 'file', 'role',
            'appKey', 'appSession', 'appUser', 'installation', 'hook',
        ];

        foreach ($parameters as $parameter) {
            Route::pattern($parameter, '[0-9]{1,18}');
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureAuthorization();
        $this->configureRateLimiting();
        $this->configureEvents();
        $this->configurePlugins();

        // A mozia-cli token without an expiry is never accepted (CliTokens::acceptable).
        Sanctum::authenticateAccessTokensUsing(
            fn (PersonalAccessToken $token, bool $isValid): bool => $isValid && CliTokens::acceptable($token)
        );

        // Hosted builds must not fall back to the OSS no-op quota services.
        app(HostedDistributionGuard::class)->enforce($this->app);
    }

    /**
     * Super admins bypass policies; key principals receive only the capability
     * already authorized for the current route and tenant.
     */
    protected function configureAuthorization(): void
    {
        Gate::before(function (?User $user): ?bool {
            // Super admins bypass all policies
            if ($user?->isSuperAdmin()) {
                return true;
            }

            $principal = request()->attributes->get('principal');

            if ($principal instanceof PrincipalDTO && $principal->isKey()) {
                $appKey = $principal->appKey;
                $routeApp = request()->route('app');
                $routeAppId = is_object($routeApp) ? $routeApp->id : (is_numeric($routeApp) ? (int) $routeApp : null);

                if ($appKey === null || ($routeAppId !== null && $appKey->app_id !== $routeAppId)) {
                    return false;
                }

                return app(AppKeyCapabilityRegistry::class)->allows(
                    $appKey,
                    request()->route()?->getName(),
                    request()->method(),
                );
            }

            return null;
        });
    }

    protected function configureRateLimiting(): void
    {
        RateLimiter::for('sdk', function (Request $request) {
            $requestsPerMinute = config('mozia.rate_limit.sdk_requests_per_minute', 120);
            $prefix = config('mozia.rate_limit.key_prefix', 'mozia:rate');
            $app = $request->route('app');
            $appId = $app ? (is_object($app) ? $app->id : $app) : $request->ip();

            return Limit::perMinute($requestsPerMinute)->by("{$prefix}:{$appId}");
        });

        // app-login, app-signup and app-forgot-password are registered in
        // FortifyServiceProvider, which boots after this one. Definitions here were
        // silently overwritten and had no effect; their per-IP limits now live there as
        // backstops alongside the per-account keys. Do not re-add them here.
        RateLimiter::for('app-reset-password', fn (Request $request) => Limit::perMinute(5)->by(
            $request->ip().'|reset',
        ));
    }

    protected function configureEvents(): void
    {
        Event::listen(MoziaEvent::class, TrackEventAnalytics::class);
        Event::listen(CollectionCreated::class, CreateCollectionPartition::class);
        Event::listen(RecordCreated::class, InvalidateRecordCache::class);
        Event::listen(RecordUpdated::class, InvalidateRecordCache::class);
        Event::listen(RecordDeleted::class, InvalidateRecordCache::class);

        Event::listen(RecordCreated::class, RealtimeEventBroadcaster::class);
        Event::listen(RecordUpdated::class, RealtimeEventBroadcaster::class);
        Event::listen(RecordDeleted::class, RealtimeEventBroadcaster::class);

        Event::listen(RecordCreated::class, RecordVersionHistory::class);
        Event::listen(RecordUpdated::class, RecordVersionHistory::class);
        Event::listen(RecordDeleted::class, RecordVersionHistory::class);
    }

    protected function configurePlugins(): void
    {
        $manager = $this->app->make(PluginManager::class);
        $manager->discover();
        $manager->boot();
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null
        );
    }
}
