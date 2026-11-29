<?php

namespace App\Providers;

use App\Support\Backup\MaintenanceWindow;
use Illuminate\Foundation\Events\MaintenanceModeDisabled;
use Illuminate\Foundation\Events\MaintenanceModeEnabled;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Opens and closes the maintenance-window record, which Laravel does not keep
 * (MaintenanceWindow): a database dump made outside this container is accepted only if its
 * data holds the window's token.
 */
class BackupServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Event::listen(MaintenanceModeEnabled::class, fn () => MaintenanceWindow::open());
        Event::listen(MaintenanceModeDisabled::class, fn () => MaintenanceWindow::close());
    }
}
