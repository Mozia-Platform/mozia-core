<?php

use App\Http\Controllers\Api\BroadcastAuthController;
use App\Http\Controllers\Api\CloudFunctionController;
use App\Http\Controllers\Api\DevtoolsController;
use App\Http\Controllers\Api\PushController;
use App\Http\Controllers\Api\RealtimeController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Platform API Routes (Realtime, Push, Cloud Code)
|--------------------------------------------------------------------------
|
| These routes provide core MBaaS platform features and are protected
| by the same middleware as other app-scoped API routes.
|
*/

Route::middleware(['mozia.throttle-unauthenticated', 'mozia.app-auth', 'mozia.throttle-sdk', 'mozia.quota', 'mozia.scope', 'mozia.log-request'])->prefix('apps/{app}')->group(function (): void {
    Route::post('/realtime/subscribe', [RealtimeController::class, 'subscribe'])
        ->name('api.realtime.subscribe');
    Route::post('/realtime/unsubscribe', [RealtimeController::class, 'unsubscribe'])
        ->name('api.realtime.unsubscribe');
    Route::post('/realtime/heartbeat', [RealtimeController::class, 'heartbeat'])
        ->name('api.realtime.heartbeat');
    Route::post('/realtime/disconnect', [RealtimeController::class, 'disconnect'])
        ->name('api.realtime.disconnect');
    Route::post('/broadcasting/auth', [BroadcastAuthController::class, 'auth'])
        ->name('api.broadcasting.auth');
});

Route::middleware(['mozia.throttle-unauthenticated', 'mozia.api-key', 'mozia.throttle-sdk', 'mozia.quota', 'mozia.scope', 'mozia.log-request'])->prefix('apps/{app}')->group(function (): void {

    // Push notifications
    Route::post('/push/send', [PushController::class, 'send'])
        ->name('api.push.send');
    // Push-05: history, cancellation, authorized manual retry.
    Route::get('/push/notifications', [\App\Http\Controllers\Api\NotificationController::class, 'index'])
        ->name('api.push.notifications.index');
    Route::get('/push/notifications/{notification}', [\App\Http\Controllers\Api\NotificationController::class, 'show'])
        ->name('api.push.notifications.show');
    Route::delete('/push/notifications/{notification}', [\App\Http\Controllers\Api\NotificationController::class, 'cancel'])
        ->name('api.push.notifications.cancel');
    Route::post('/push/notifications/{notification}/retry', [\App\Http\Controllers\Api\NotificationController::class, 'retry'])
        ->name('api.push.notifications.retry');

    // Cloud functions
    Route::get('/functions', [CloudFunctionController::class, 'index'])
        ->name('api.functions.index');
    Route::post('/functions', [CloudFunctionController::class, 'store'])
        ->name('api.functions.store');
    Route::put('/functions/{name}', [CloudFunctionController::class, 'update'])
        ->name('api.functions.update');
    Route::post('/functions/{name}', [CloudFunctionController::class, 'invoke'])
        ->name('api.functions.invoke');

    // Cloud hooks
    Route::get('/hooks', [CloudFunctionController::class, 'indexHooks'])
        ->name('api.hooks.index');
    Route::post('/hooks', [CloudFunctionController::class, 'storeHook'])
        ->name('api.hooks.store');
    Route::put('/hooks/{hook}', [CloudFunctionController::class, 'updateHook'])
        ->name('api.hooks.update');
    Route::delete('/hooks/{hook}', [CloudFunctionController::class, 'destroyHook'])
        ->name('api.hooks.destroy');

    // Devtools API
    Route::middleware('mozia.devtools')->prefix('devtools')->group(function (): void {
        Route::get('/record-versions', [DevtoolsController::class, 'recordVersions'])
            ->name('api.devtools.record-versions');
        Route::get('/records-by-collection', [DevtoolsController::class, 'recordsByCollection'])
            ->name('api.devtools.records-by-collection');
        Route::post('/query/explain', [DevtoolsController::class, 'queryExplain'])
            ->name('api.devtools.query-explain');
        Route::get('/api-logs', [DevtoolsController::class, 'apiRequestLogs'])
            ->name('api.devtools.api-logs');
        Route::post('/replay', [DevtoolsController::class, 'replayRequest'])
            ->name('api.devtools.replay');
    });
});
