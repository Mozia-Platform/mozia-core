<?php

namespace App\Providers;

use App\Contracts\QuotaServiceInterface;
use App\Contracts\QuotaUsageTrackerInterface;
use App\Events\CollectionCreated;
use App\Events\RecordCreated;
use App\Events\RecordDeleted;
use App\Events\RecordUpdated;
use App\Http\Middleware\ThrottleUnauthenticatedSdkRequests;
use App\Listeners\CreateCollectionPartition;
use App\Listeners\InvalidateRecordCache;
use App\Listeners\RecordVersionHistory;
use App\Listeners\TrackEventAnalytics;
use App\Models\User;
use App\Realtime\RealtimeEventBroadcaster;
use App\Rules\NoNulCharacter;
use App\Services\NullQuotaService;
use App\Services\NullQuotaUsageTracker;
use App\Services\Push\DatabasePushProviderConfigResolver;
use App\Services\Push\PushProviderConfigResolverInterface;
use App\Support\Database\Dialect\DialectResolver;
use App\Support\Database\MySql\MoziaMariaDbConnection;
use App\Support\Database\MySql\MoziaMySqlConnection;
use App\Support\Plugins\PluginManager;
use App\Support\PrincipalDTO;
use App\Support\Security\AppKeyCapabilityRegistry;
use App\Support\Security\CliTokens;
use App\Support\Security\HostedDistributionGuard;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator as ValidationValidator;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Plugins\RateLimit\RateLimitPlugin;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(PluginManager::class);
        $this->app->singleton(DialectResolver::class);

        // D6: on MySQL and MariaDB, `timestamp` columns are created as DATETIME (no 2038
        // limit, no session time-zone conversion). Laravel builds connections lazily, so
        // these are in place before the first one is made.
        Connection::resolverFor('mysql', fn ($pdo, $database, $prefix, $config) => new MoziaMySqlConnection($pdo, $database, $prefix, $config));
        Connection::resolverFor('mariadb', fn ($pdo, $database, $prefix, $config) => new MoziaMariaDbConnection($pdo, $database, $prefix, $config));

        // Bind quota interfaces to null implementations when mozia-cloud has not already bound them.
        if (! $this->app->bound(QuotaServiceInterface::class)) {
            $this->app->singleton(QuotaServiceInterface::class, NullQuotaService::class);
        }
        if (! $this->app->bound(QuotaUsageTrackerInterface::class)) {
            $this->app->singleton(QuotaUsageTrackerInterface::class, NullQuotaUsageTracker::class);
        }

        // Push provider-credential resolver. The open-source default is the database-backed
        // resolver over the encrypted push_provider_configs store; an app with no enabled, valid
        // configuration still resolves to null, so Push stays disabled by default. The binding is
        // the extension seam for a future secret-provider backend (or a Cloud resolver), with no
        // Cloud dependency in the default path — mozia-cloud may bind its own first.
        if (! $this->app->bound(PushProviderConfigResolverInterface::class)) {
            $this->app->singleton(PushProviderConfigResolverInterface::class, DatabasePushProviderConfigResolver::class);
        }

        // Transactional outbox for domain events (REL 1.4.0 webhooks). Core mutation services
        // depend only on the interface; it resolves to the database outbox when webhooks are
        // available (and the implementation is present), otherwise to a no-op — so Core has no
        // behavioural dependency on the Webhooks feature. mozia-cloud may bind its own first.
        if (! $this->app->bound(\App\Contracts\DomainEventOutbox::class)) {
            $this->app->singleton(\App\Contracts\DomainEventOutbox::class, function ($app) {
                if ((bool) config('mozia.webhooks.available', true)
                    && class_exists(\App\Services\Webhooks\Outbox\DatabaseWebhookOutbox::class)) {
                    return $app->make(\App\Services\Webhooks\Outbox\DatabaseWebhookOutbox::class);
                }

                return new \App\Services\Webhooks\NullDomainEventOutbox();
            });
        }

        // SSRF-safe outbound transport for webhook deliveries (REL 1.4.0). The resolver and IP
        // policy are singletons; the transport binds destination validation to the actual
        // connection (CURLOPT_RESOLVE pinning). mozia-cloud may override any of these first.
        if (! $this->app->bound(\App\Services\Webhooks\Transport\DnsResolver::class)) {
            $this->app->singleton(
                \App\Services\Webhooks\Transport\DnsResolver::class,
                \App\Services\Webhooks\Transport\SystemDnsResolver::class,
            );
        }
        $this->app->singleton(
            \App\Services\Webhooks\Transport\IpAddressPolicy::class,
            static fn () => \App\Services\Webhooks\Transport\IpAddressPolicy::fromConfig(),
        );
        if (! $this->app->bound(\App\Services\Webhooks\Transport\WebhookTransport::class)) {
            $this->app->singleton(
                \App\Services\Webhooks\Transport\WebhookTransport::class,
                static fn ($app) => \App\Services\Webhooks\Transport\SafeCurlWebhookTransport::fromConfig(
                    $app->make(\App\Services\Webhooks\Transport\DnsResolver::class),
                    $app->make(\App\Services\Webhooks\Transport\IpAddressPolicy::class),
                ),
            );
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
        $this->configureValidation();

        // A mozia-cli token without an expiry is never accepted (CliTokens::acceptable).
        Sanctum::authenticateAccessTokensUsing(
            fn (PersonalAccessToken $token, bool $isValid): bool => $isValid && CliTokens::acceptable($token)
        );

        // Hosted builds must not fall back to the OSS no-op quota services.
        app(HostedDistributionGuard::class)->enforce($this->app);
    }

    /**
     * O24: a NUL character in any string a validator has a rule for is a 422 naming the
     * field, on every engine, instead of a PostgreSQL 500 (NoNulCharacter).
     */
    protected function configureValidation(): void
    {
        Validator::resolver(function ($translator, array $data, array $rules, array $messages, array $attributes): ValidationValidator {
            $validator = new ValidationValidator($translator, $data, $rules, $messages, $attributes);
            $validator->after(fn (ValidationValidator $validator) => NoNulCharacter::reportStrings($validator));

            return $validator;
        });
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
        // F5 (docs/operations/RATE_LIMITS.md). 'sdk' runs AFTER the app's auth middleware
        // (App\Http\Middleware\ThrottleSdkRequests) and keys only on the principal that
        // middleware verified, never on a header the client sent. It used to be one bucket
        // per app, filled before authentication: one user, or anyone who knew the app id
        // and sent no credentials at all, could throttle every user of the app.
        RateLimiter::for('sdk', function (Request $request) {
            $principal = $request->attributes->get('principal');

            if (! $principal instanceof PrincipalDTO) {
                // Core never reaches this: every SDK route authenticates first. A route
                // that still runs 'sdk' ahead of authentication gets the client-address
                // bucket, counted only when the request ends unauthenticated, so it can
                // never spend an app's budget.
                return $this->unauthenticatedSdkLimit($request)
                    ->after(fn (): bool => ! $request->attributes->get('principal') instanceof PrincipalDTO);
            }

            $prefix = config('mozia.rate_limit.key_prefix', 'mozia:rate');

            // The per-principal limit comes first: a principal already over its own
            // budget is refused before the app ceiling is touched, so one user hammering
            // after a 429 cannot drain the ceiling the others share. The converse costs one
            // slot: ThrottleRequests counts each limit as it passes it, so a request the
            // ceiling refuses has already been counted against its principal. Deferring the
            // counts with Limit::after() would avoid that, but only by counting after the
            // response, which lets any number of concurrent requests through the check.
            $limits = [
                Limit::perMinute($this->perPrincipalSdkLimit($principal->appId))
                    ->by("{$prefix}:app:{$principal->appId}:".$this->sdkPrincipalKey($request, $principal)),
            ];

            $ceiling = (int) config('mozia.rate_limit.app_requests_per_minute', 6000);

            if ($ceiling > 0) {
                $limits[] = Limit::perMinute($ceiling)->by("{$prefix}:app:{$principal->appId}");
            }

            return $limits;
        });

        // Requests that end without a verified principal: no or invalid credentials, or an
        // unknown app. Applied by App\Http\Middleware\ThrottleUnauthenticatedSdkRequests.
        RateLimiter::for(
            ThrottleUnauthenticatedSdkRequests::LIMITER,
            fn (Request $request): Limit => $this->unauthenticatedSdkLimit($request),
        );

        // app-login, app-signup and app-forgot-password are registered in
        // FortifyServiceProvider, which boots after this one. Definitions here were
        // silently overwritten and had no effect; their per-IP limits now live there as
        // backstops alongside the per-account keys. Do not re-add them here.
        RateLimiter::for('app-reset-password', fn (Request $request) => Limit::perMinute(5)->by(
            $request->ip().'|reset',
        ));
    }

    /**
     * The per-principal SDK budget of one app: the server's setting, lowered -- never
     * raised -- by the app's own setting in the rate-limit plugin when that plugin is
     * loaded and enabled for the app. The bucket key does not change with it.
     */
    protected function perPrincipalSdkLimit(int $appId): int
    {
        $serverLimit = $this->positiveRateLimitSetting('sdk_requests_per_minute', 120);
        $plugin = $this->app->make(PluginManager::class)->get('rate-limit');

        return $plugin instanceof RateLimitPlugin
            ? $plugin->perPrincipalLimit($appId, $serverLimit)
            : $serverLimit;
    }

    /**
     * The client-address bucket for SDK requests that fail authentication.
     */
    protected function unauthenticatedSdkLimit(Request $request): Limit
    {
        $prefix = config('mozia.rate_limit.key_prefix', 'mozia:rate');

        return Limit::perMinute($this->positiveRateLimitSetting('unauthenticated_requests_per_minute', 60))
            ->by("{$prefix}:unauthenticated:".$this->rateLimitClient($request));
    }

    /**
     * The verified identity one SDK budget belongs to, within its app.
     *
     * Every part comes from what the auth middleware resolved server-side (the session's
     * app user, the matched key's id, the Sanctum user), so the number of buckets is
     * bounded by real users and keys. A public client key ships inside every copy of the
     * app, so it is one identity shared by all of the app's anonymous clients; it is
     * split by client address, or one client could exhaust it for everyone.
     */
    protected function sdkPrincipalKey(Request $request, PrincipalDTO $principal): string
    {
        return match (true) {
            $principal->isAppUser() => "user:{$principal->appUserId}",
            $principal->isDashboardUser() => "dashboard:{$principal->dashboardUserId}",
            $principal->isPublicKey() => "key:{$principal->appKey?->id}:".$this->rateLimitClient($request),
            default => "key:{$principal->appKey?->id}",
        };
    }

    /**
     * The client a request is attributed to, for address-keyed SDK limits.
     *
     * Built from $request->ip(), which honours X-Forwarded-For only from the proxies in
     * config/trustedproxy.php (TRUSTED_PROXIES); the header itself is never read here.
     * IPv4 is bucketed per address. IPv6 is bucketed per network of the configured prefix
     * (default /64), so rotating addresses inside one allocation lands in one bucket. An
     * IPv4-mapped IPv6 address counts as the IPv4 address it carries.
     */
    protected function rateLimitClient(Request $request): string
    {
        $ip = (string) $request->ip();

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return "ip:{$ip}";
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            // No usable address: every such request shares one bucket.
            return 'ip:unknown';
        }

        $packed = (string) inet_pton($ip);

        if (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return 'ip:'.inet_ntop(substr($packed, 12));
        }

        $length = (int) config('mozia.rate_limit.ipv6_prefix_length', 64);
        $length = $length >= 1 && $length <= 128 ? $length : 64;

        $network = substr($packed, 0, intdiv($length, 8));

        if ($length % 8 !== 0) {
            $network .= chr(ord($packed[intdiv($length, 8)]) & (0xFF << (8 - $length % 8)) & 0xFF);
        }

        return 'ip6:'.inet_ntop(str_pad($network, 16, "\0")).'/'.$length;
    }

    /**
     * A per-minute count from config('mozia.rate_limit'); anything below 1 means the default.
     */
    protected function positiveRateLimitSetting(string $name, int $default): int
    {
        $value = (int) config("mozia.rate_limit.{$name}", $default);

        return $value >= 1 ? $value : $default;
    }

    /**
     * Every concrete MoziaEvent the analytics listener must observe.
     *
     * Laravel dispatches listeners registered for an event's own class (and its
     * interfaces), never for a parent class, so registering TrackEventAnalytics on the
     * abstract MoziaEvent fired for nothing (PL-F2-1). Each concrete event is listed.
     *
     * @var list<class-string>
     */
    private const MOZIA_EVENTS = [
        \App\Events\AppCreated::class,
        \App\Events\AppUserLoggedIn::class,
        \App\Events\AppUserRegistered::class,
        \App\Events\CollectionCreated::class,
        \App\Events\CollectionDeleted::class,
        \App\Events\FileDeleted::class,
        \App\Events\FileUploaded::class,
        \App\Events\RecordCreated::class,
        \App\Events\RecordDeleted::class,
        \App\Events\RecordUpdated::class,
    ];

    protected function configureEvents(): void
    {
        foreach (self::MOZIA_EVENTS as $moziaEvent) {
            Event::listen($moziaEvent, TrackEventAnalytics::class);
        }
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
