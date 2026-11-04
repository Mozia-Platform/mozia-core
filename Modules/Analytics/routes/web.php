<?php

use Illuminate\Support\Facades\Route;
use Modules\Analytics\app\Http\Controllers\AnalyticsPageController;

Route::middleware(['auth', 'verified'])->group(function (): void {
    Route::get('/apps/{app}/analytics', [AnalyticsPageController::class, 'index'])->name('analytics.index');
});
