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

    public function routes(): void
    {
        Route::middleware(['mozia.context'])->prefix('api/apps/{app}')->group(function (): void {
            Route::get('/analytics/export', [AnalyticsExportController::class, 'export'])->name('api.analytics.export');
        });
    }
}
