<?php

namespace App\Providers;

use App\Support\Backup\MaintenanceWindow;
use Illuminate\Foundation\Events\MaintenanceModeDisabled;
use Illuminate\Foundation\Events\MaintenanceModeEnabled;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Records when a maintenance window begins, which Laravel does not (MaintenanceWindow): a
 * database dump made outside this container is accepted only if it finished inside it.
 */
class BackupServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Event::listen(MaintenanceModeEnabled::class, fn () => MaintenanceWindow::record());
        Event::listen(MaintenanceModeDisabled::class, fn () => MaintenanceWindow::clear());
    }
}
