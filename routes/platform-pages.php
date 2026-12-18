<?php

use App\Http\Controllers\Pages\PlatformPageController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])->group(function (): void {
    Route::get('/apps/{app}/overview', [PlatformPageController::class, 'overview'])->name('apps.overview');
    Route::get('/apps/{app}/users', [PlatformPageController::class, 'users'])->name('apps.users.index');
    Route::get('/apps/{app}/realtime', [PlatformPageController::class, 'realtime'])->name('apps.realtime.index');
    Route::get('/apps/{app}/push', [PlatformPageController::class, 'push'])->name('apps.push.index');
    Route::get('/apps/{app}/webhooks', [PlatformPageController::class, 'webhooks'])->name('apps.webhooks.index');
    Route::get('/apps/{app}/lifecycle-hooks', [PlatformPageController::class, 'lifecycleHooks'])->name('apps.lifecycle-hooks.index');
    Route::get('/apps/{app}/functions', [PlatformPageController::class, 'functions'])->name('apps.functions.index');
    Route::get('/apps/{app}/cloud-code/functions', [PlatformPageController::class, 'cloudFunctions'])->name('apps.cloud-functions.index');
    Route::get('/apps/{app}/cloud-code/hooks', [PlatformPageController::class, 'cloudHooks'])->name('apps.cloud-hooks.index');
    Route::middleware('mozia.devtools')->group(function (): void {
        Route::get('/apps/{app}/devtools/query-playground', [PlatformPageController::class, 'queryPlayground'])->name('apps.devtools.query-playground');
        Route::get('/apps/{app}/devtools/realtime-tester', [PlatformPageController::class, 'realtimeTester'])->name('apps.devtools.realtime-tester');
        Route::get('/apps/{app}/devtools/event-logs', [PlatformPageController::class, 'eventLogs'])->name('apps.devtools.event-logs');
        Route::get('/apps/{app}/devtools/time-travel', [PlatformPageController::class, 'timeTravel'])->name('apps.devtools.time-travel');
        Route::get('/apps/{app}/devtools/query-analyzer', [PlatformPageController::class, 'queryAnalyzer'])->name('apps.devtools.query-analyzer');
        Route::get('/apps/{app}/devtools/event-inspector', [PlatformPageController::class, 'eventInspector'])->name('apps.devtools.event-inspector');
        Route::get('/apps/{app}/devtools/subscription-visualizer', [PlatformPageController::class, 'subscriptionVisualizer'])->name('apps.devtools.subscription-visualizer');
        Route::get('/apps/{app}/devtools/api-debugger', [PlatformPageController::class, 'apiDebugger'])->name('apps.devtools.api-debugger');
    });
    Route::get('/apps/{app}/monitoring', [PlatformPageController::class, 'monitoring'])->name('apps.monitoring');
});
