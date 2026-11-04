<?php

namespace Modules\Apps\app\Providers;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Policies\AppPolicy;
use Modules\Apps\app\Repositories\AppRepository;
use Modules\Apps\app\Services\AppService;

class AppsServiceProvider extends ServiceProvider
{
    protected string $moduleName = 'Apps';

    protected string $moduleNameLower = 'apps';

    public function boot(): void
    {
        $this->registerPolicies();
    }

    public function register(): void
    {
        $this->app->singleton(AppRepository::class);
        $this->app->singleton(AppService::class);
    }

    protected function registerPolicies(): void
    {
        Gate::policy(App::class, AppPolicy::class);
    }
}
