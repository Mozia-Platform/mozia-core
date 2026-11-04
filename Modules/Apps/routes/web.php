<?php

use Illuminate\Support\Facades\Route;
use Modules\Apps\app\Http\Controllers\AppAuthPageController;
use Modules\Apps\app\Http\Controllers\AppPageController;
use Modules\Apps\app\Http\Controllers\AppRolePageController;
use Modules\Apps\app\Http\Controllers\AppSettingsPageController;

/*
|--------------------------------------------------------------------------
| Per-App Authentication Pages (public – no auth required)
|--------------------------------------------------------------------------
*/
Route::prefix('apps/{app}/auth')->group(function (): void {
    Route::get('/login', [AppAuthPageController::class, 'login'])->name('apps.auth.login');
    Route::get('/signup', [AppAuthPageController::class, 'signup'])->name('apps.auth.signup');
});

/*
|--------------------------------------------------------------------------
| Dashboard Pages (requires auth)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'verified'])->group(function (): void {
    Route::get('/apps', [AppPageController::class, 'index'])->name('apps.index');
    Route::get('/apps/create', [AppPageController::class, 'create'])->name('apps.create');
    Route::get('/apps/{app}', [AppPageController::class, 'show'])->name('apps.show');
    Route::get('/apps/{app}/roles', [AppRolePageController::class, 'index'])->name('apps.roles.index');
    Route::get('/apps/{app}/settings', [AppSettingsPageController::class, 'index'])->name('apps.settings.index');
});
