<?php

namespace Modules\Records\app\Providers;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Policies\RecordPolicy;
use Modules\Records\app\Repositories\RecordRepository;
use Modules\Records\app\Services\RecordService;

class RecordsServiceProvider extends ServiceProvider
{
    protected string $moduleName = 'Records';

    protected string $moduleNameLower = 'records';

    public function boot(): void
    {
        $this->registerPolicies();
    }

    public function register(): void
    {
        $this->app->singleton(RecordRepository::class);
        $this->app->singleton(RecordService::class);
    }

    protected function registerPolicies(): void
    {
        Gate::policy(Record::class, RecordPolicy::class);
    }
}
