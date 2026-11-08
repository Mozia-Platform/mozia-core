<?php

use App\Http\Middleware\EnsureRegistrationEnabled;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Laravel\Fortify\Http\Controllers\RegisteredUserController;

Route::get('/', function () {
    return Inertia::render('welcome', [
        'canRegister' => (bool) config('mozia.registration.enabled'),
    ]);
})->name('home');

// Dashboard registration (REL-05): Fortify's own controller, under Fortify's route names,
// but only when the deployment enabled it -- see config/mozia.php `registration`.
Route::middleware(['guest:'.config('fortify.guard'), EnsureRegistrationEnabled::class])->group(function (): void {
    Route::get('register', [RegisteredUserController::class, 'create'])->name('register');
    Route::post('register', [RegisteredUserController::class, 'store'])
        ->middleware('throttle:register')
        ->name('register.store');
});

Route::get('dashboard', function () {
    return Inertia::render('dashboard');
})->middleware(['auth', 'verified'])->name('dashboard');

require __DIR__.'/settings.php';
require __DIR__.'/platform-pages.php';
