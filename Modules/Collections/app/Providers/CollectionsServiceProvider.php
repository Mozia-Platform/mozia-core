<?php

namespace Modules\Collections\app\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\Collections\app\Repositories\CollectionRepository;
use Modules\Collections\app\Services\CollectionService;

class CollectionsServiceProvider extends ServiceProvider
{
    protected string $moduleName = 'Collections';

    protected string $moduleNameLower = 'collections';

    public function boot(): void
    {
        //
    }

    public function register(): void
    {
        $this->app->singleton(CollectionRepository::class);
        $this->app->singleton(CollectionService::class);
    }
}
