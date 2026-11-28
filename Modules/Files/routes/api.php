<?php

use Illuminate\Support\Facades\Route;
use Modules\Files\app\Http\Controllers\FileController;

Route::middleware(['mozia.throttle-unauthenticated', 'mozia.app-auth', 'mozia.throttle-sdk', 'mozia.quota', 'mozia.scope', 'mozia.log-request'])->prefix('apps/{app}')->group(function (): void {
    Route::get('/files', [FileController::class, 'index'])->name('api.files.index');
    Route::post('/files', [FileController::class, 'store'])->name('api.files.store');
    Route::get('/files/{file}', [FileController::class, 'show'])->name('api.files.show');
    Route::delete('/files/{file}', [FileController::class, 'destroy'])->name('api.files.destroy');
});
