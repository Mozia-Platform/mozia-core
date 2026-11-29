<?php

namespace Plugins\RateLimit;

use App\Enums\PluginConfigVisibility;
use App\Models\AppPlugin;
use App\Support\Plugins\BasePlugin;
use Closure;
use Illuminate\Support\Facades\Route;

/**
 * A per-app SDK rate limit, set by the app's owner, that can only LOWER the server's.
 *
 * `requests_per_minute` is the budget of ONE verified principal of the app -- an app user,
 * a key, a dashboard user, a public client key at one client address -- the same budget
 * `MOZIA_RATE_LIMIT_SDK_REQUESTS` sets for every app (docs/operations/RATE_LIMITS.md). The
 * `sdk` limiter (AppServiceProvider) applies the lower of the two. The app-wide ceiling and
 * the unauthenticated address budget are the server's alone.
 *
 * Up to 1.1.2 the setting was stored and reported but enforced nowhere. A value above the
 * server's limit could never take effect, so it is now refused when saved; one stored
 * before is ignored in favour of the server's limit, as is anything that is not a whole
 * number of at least 1.
 */
class RateLimitPlugin extends BasePlugin
{
    public const SETTING = 'requests_per_minute';

    public function id(): string
    {
        return 'rate-limit';
    }

    public function name(): string
    {
        return 'Per-App Rate Limit';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function description(): string
    {
        return 'Configure custom rate limits per app.';
    }

    public function category(): string
    {
        return 'rate-limit';
    }

    public function configSchema(): array
    {
        return [
            self::SETTING => PluginConfigVisibility::Public,
        ];
    }

    public function configRules(): array
    {
        $max = $this->serverLimit();

        return [
            self::SETTING => [
                'nullable',
                'integer',
                'min:1',
                function (string $attribute, mixed $value, Closure $fail) use ($max): void {
                    if (is_bool($value)) {
                        $fail('The requests_per_minute setting must be a whole number of requests per minute.');

                        return;
                    }

                    if (is_numeric($value) && (int) $value > $max) {
                        $fail("The requests_per_minute setting can only lower this server's SDK limit of {$max} requests per minute per user or key; it cannot raise it.");
                    }
                },
            ],
        ];
    }

    /**
     * The rate-limit/config route runs the SDK middleware stack, as search, the analytics
     * export and the payments routes do; it used to run `mozia.context` alone, with no rate
     * limit. Keys still need `app.read` for it (AppKeyCapabilityRegistry).
     */
    public function routes(): void
    {
        Route::middleware(['mozia.throttle-unauthenticated', 'mozia.app-auth', 'mozia.throttle-sdk'])
            ->prefix('api/apps/{app}')
            ->group(function (): void {
                Route::get('/rate-limit/config', [RateLimitController::class, 'config'])->name('api.rate-limit.config');
            });
    }

    /**
     * The server's per-principal SDK limit, read as the `sdk` limiter reads it: a value
     * below 1 means the default.
     */
    public function serverLimit(): int
    {
        $value = (int) config('mozia.rate_limit.sdk_requests_per_minute', 120);

        return $value >= 1 ? $value : 120;
    }

    /**
     * The per-principal SDK limit for one app: the server's, lowered by the app's enabled
     * plugin setting when that is a whole number from 1 up. Never above the server's.
     */
    public function perPrincipalLimit(int $appId, int $serverLimit): int
    {
        $plugin = AppPlugin::query()
            ->where('app_id', $appId)
            ->where('plugin_id', $this->id())
            ->where('enabled', true)
            ->first();

        $configured = $plugin === null ? null : $this->configuredLimit($plugin->config ?? []);

        return $configured === null ? $serverLimit : min($configured, $serverLimit);
    }

    /**
     * The stored setting as a limit, or null when it is absent or not a whole number of at
     * least 1 (such a value cannot be saved since 1.1.2, but may have been before).
     *
     * Read with the same test as the `integer` validation rule (FILTER_VALIDATE_INT), so a
     * value that passed validation is enforced exactly as it was accepted.
     *
     * @param  array<string, mixed>  $config
     */
    public function configuredLimit(array $config): ?int
    {
        $value = $config[self::SETTING] ?? null;

        if (! is_int($value) && ! is_float($value) && ! is_string($value)) {
            return null;
        }

        $limit = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $limit === false ? null : $limit;
    }
}
