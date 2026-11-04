<?php

namespace Modules\CloudCode\app\Providers;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Modules\CloudCode\app\Events\RecordSaved;
use Modules\CloudCode\app\Events\RecordSaving;
use Modules\CloudCode\app\Listeners\AfterRecordSaved;
use Modules\CloudCode\app\Listeners\BeforeRecordSaving;
use Modules\CloudCode\app\Services\CloudCodeService;

class CloudCodeServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Event::listen(RecordSaving::class, BeforeRecordSaving::class);
        Event::listen(RecordSaved::class, AfterRecordSaved::class);
    }

    public function register(): void
    {
        $this->app->singleton(CloudCodeService::class);
    }
}
