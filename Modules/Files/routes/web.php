<?php

use Illuminate\Support\Facades\Route;
use Modules\Files\app\Http\Controllers\FilePageController;

Route::middleware(['auth', 'verified'])->group(function (): void {
    Route::get('/apps/{app}/files', [FilePageController::class, 'index'])->name('files.index');
});
