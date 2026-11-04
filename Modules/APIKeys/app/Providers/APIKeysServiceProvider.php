<?php

namespace Modules\APIKeys\app\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\APIKeys\app\Services\ApiKeyService;

class APIKeysServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        //
    }

    public function register(): void
    {
        $this->app->singleton(ApiKeyService::class);
    }
}
