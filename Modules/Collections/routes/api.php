<?php

use Illuminate\Support\Facades\Route;
use Modules\Collections\app\Http\Controllers\CollectionController;
use Modules\Collections\app\Http\Controllers\CollectionMigrationController;

Route::middleware(['mozia.throttle-unauthenticated', 'mozia.app-auth', 'mozia.throttle-sdk', 'mozia.quota', 'mozia.scope', 'mozia.log-request'])->prefix('apps/{app}')->group(function (): void {
    Route::get('/collections', [CollectionController::class, 'index'])->name('api.collections.index');
    Route::post('/collections', [CollectionController::class, 'store'])->name('api.collections.store');
    Route::get('/collections/{collection}', [CollectionController::class, 'show'])->name('api.collections.show');
    Route::put('/collections/{collection}', [CollectionController::class, 'update'])->name('api.collections.update');
    Route::delete('/collections/{collection}', [CollectionController::class, 'destroy'])->name('api.collections.destroy');

    Route::get('/collections/{collection}/migrations', [CollectionMigrationController::class, 'index'])->name('api.collections.migrations.index');
    Route::post('/collections/{collection}/migrations/rollback', [CollectionMigrationController::class, 'rollback'])->name('api.collections.migrations.rollback');
});
