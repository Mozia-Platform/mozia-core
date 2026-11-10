<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * REL-07B: retention. Nothing is scheduled unless MOZIA_RETENTION_SCHEDULE=true, and even
 * then mozia:prune only touches categories with a configured period. Each task runs on one
 * server and never overlaps itself.
 */
if (config('mozia.retention.schedule')) {
    Schedule::command('mozia:prune --force')
        ->dailyAt('03:15')
        ->withoutOverlapping()
        ->onOneServer();

    // Dashboard password-reset tokens past the expiry in config/auth.php.
    Schedule::command('auth:clear-resets')->dailyAt('03:30')->onOneServer();

    if (filled(config('mozia.retention.failed_jobs_hours'))) {
        Schedule::command('queue:prune-failed', ['--hours' => (int) config('mozia.retention.failed_jobs_hours')])
            ->dailyAt('03:35')->onOneServer();
    }

    if (filled(config('mozia.retention.expired_sanctum_tokens_hours'))) {
        Schedule::command('sanctum:prune-expired', ['--hours' => (int) config('mozia.retention.expired_sanctum_tokens_hours')])
            ->dailyAt('03:40')->onOneServer();
    }
}
