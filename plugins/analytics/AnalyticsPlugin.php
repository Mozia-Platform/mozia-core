<?php

namespace Plugins\Analytics;

use App\Support\Plugins\BasePlugin;
use Illuminate\Support\Facades\Route;

class AnalyticsPlugin extends BasePlugin
{
    public function id(): string
    {
        return 'analytics';
    }

    public function name(): string
    {
        return 'Analytics Export';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function description(): string
    {
        return 'Export analytics events as CSV or JSON.';
    }

    public function category(): string
    {
        return 'analytics';
    }

    /**
     * MZ-2026-008: the export runs the SDK middleware stack of the module analytics routes
     * -- address budget, authentication, principal budget -- in the order bootstrap/app.php
     * pins ahead of route-model binding, and AnalyticsExportController authorizes the
     * caller before it looks at the plugin.
     *
     * It used to run `mozia.context` alone: no rate limit, and no authorization beyond
     * authentication, so any signed-in app user of the app could export its analytics.
     * `mozia.context` cannot simply be given the limiters: it reads the bound {app} model,
     * so it runs after binding, and the priority list would then put the principal budget
     * in front of authentication, where it sees no principal. `mozia.app-auth` resolves
     * {app} itself and accepts the same three credentials -- session token, app key,
     * Sanctum -- into the same principal, and refuses a key of another app with 403 as the
     * records routes do.
     */
    public function routes(): void
    {
        Route::middleware(['mozia.throttle-unauthenticated', 'mozia.app-auth', 'mozia.throttle-sdk'])
            ->prefix('api/apps/{app}')
            ->group(function (): void {
                Route::get('/analytics/export', [AnalyticsExportController::class, 'export'])->name('api.analytics.export');
            });
    }
}
