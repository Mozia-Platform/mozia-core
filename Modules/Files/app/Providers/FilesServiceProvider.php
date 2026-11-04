<?php

namespace Modules\Files\app\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\Files\app\Services\FileAuthorizationService;
use Modules\Files\app\Services\FileService;

class FilesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        //
    }

    public function register(): void
    {
        $this->app->singleton(FileService::class);
        $this->app->singleton(FileAuthorizationService::class);
    }
}
