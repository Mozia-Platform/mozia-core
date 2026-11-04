<?php

namespace Modules\Analytics\app\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\Analytics\app\Services\AnalyticsService;

class AnalyticsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        //
    }

    public function register(): void
    {
        $this->app->singleton(AnalyticsService::class);
    }
}
