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

/*
 * Push-05 delivery scheduler + reconciler. Runs the due-delivery dispatch every minute (the
 * recovery path for a lost after-commit dispatch, and the drain on shared hosting via cron). A
 * no-op when nothing is due. Operators can disable it with MOZIA_PUSH_DISPATCH_SCHEDULE=false if
 * they drive it another way; history pruning runs with the retention schedule.
 */
if (config('mozia.push.dispatch_schedule', true)) {
    Schedule::command('mozia:push-dispatch')
        ->everyMinute()
        ->withoutOverlapping()
        ->onOneServer();
}

if (config('mozia.retention.schedule')) {
    Schedule::command('mozia:push-prune')
        ->dailyAt('03:40')
        ->withoutOverlapping()
        ->onOneServer();
}

/*
 * Webhooks (REL 1.4.0). The minutely reconciler fans out the transactional outbox and
 * (re)dispatches due or abandoned deliveries; mutual exclusion lives in each job's atomic claim.
 * History pruning runs with the retention schedule.
 */
if (config('mozia.webhooks.available', true) && config('mozia.webhooks.dispatch_schedule', true)) {
    Schedule::command('mozia:webhook-dispatch')
        ->everyMinute()
        ->withoutOverlapping()
        ->onOneServer();
}

if (config('mozia.retention.schedule')) {
    Schedule::command('mozia:webhook-prune')
        ->dailyAt('03:45')
        ->withoutOverlapping()
        ->onOneServer();
}

/*
 * Lifecycle Hooks (Core 1.5.0). The minutely reconciler re-dispatches due or abandoned AFTER-hook
 * deliveries; mutual exclusion lives in each job's atomic claim. BEFORE hooks are synchronous and
 * need no scheduler. History pruning runs with the retention schedule.
 */
if (config('mozia.lifecycle_hooks.available', true) && config('mozia.lifecycle_hooks.after.dispatch_schedule', true)) {
    Schedule::command('mozia:lifecycle-hook-dispatch')
        ->everyMinute()
        ->withoutOverlapping()
        ->onOneServer();
}

if (config('mozia.retention.schedule')) {
    Schedule::command('mozia:lifecycle-hook-prune')
        ->dailyAt('03:50')
        ->withoutOverlapping()
        ->onOneServer();
}

/*
 * OSS Functions Runtime (Core 1.6.0). The minutely reconciler re-dispatches due or abandoned async
 * invocations; mutual exclusion lives in each invocation's atomic fenced claim. This is also how an
 * invocation whose worker crashed between claim and record is recovered (at-least-once).
 */
if (config('mozia.functions.available', false) && config('mozia.functions.dispatch_schedule', true)) {
    Schedule::command('mozia:function-invoke-dispatch')
        ->everyMinute()
        ->withoutOverlapping()
        ->onOneServer();

    // Worker-crash orphan recovery: reclaim sandbox containers/dirs a SIGKILLed worker left behind.
    Schedule::command('mozia:function-prune-sandboxes')
        ->everyFiveMinutes()
        ->withoutOverlapping()
        ->onOneServer();
}
