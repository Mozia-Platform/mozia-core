<?php

use Illuminate\Support\Facades\Route;
use Modules\Records\app\Http\Controllers\RecordController;

Route::middleware(['mozia.throttle-unauthenticated', 'mozia.app-auth', 'mozia.throttle-sdk', 'mozia.quota', 'mozia.scope', 'mozia.log-request'])->prefix('apps/{app}/collections/{collection}')->group(function (): void {
    Route::get('/records', [RecordController::class, 'index'])->name('api.records.index');
    Route::post('/records', [RecordController::class, 'store'])->name('api.records.store');
    Route::get('/records/{record}', [RecordController::class, 'show'])->name('api.records.show');
    Route::put('/records/{record}', [RecordController::class, 'update'])->name('api.records.update');
    Route::patch('/records/{record}', [RecordController::class, 'update'])->name('api.records.patch');
    Route::delete('/records/{record}', [RecordController::class, 'destroy'])->name('api.records.destroy');
});
