<?php

use Illuminate\Support\Facades\Route;
use Modules\Analytics\app\Http\Controllers\AnalyticsController;

Route::middleware(['mozia.throttle-unauthenticated', 'mozia.app-auth', 'mozia.throttle-sdk', 'mozia.scope', 'mozia.log-request'])->prefix('apps/{app}')->group(function (): void {
    Route::get('/analytics', [AnalyticsController::class, 'index'])->name('api.analytics.index');
    Route::post('/analytics', [AnalyticsController::class, 'store'])->name('api.analytics.store');
    Route::get('/analytics/summary', [AnalyticsController::class, 'summary'])->name('api.analytics.summary');
});
