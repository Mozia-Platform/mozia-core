<?php

use App\Http\Controllers\Api\CliAuthController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Module-specific API routes are loaded by each module's RouteServiceProvider.
| This file is for any global API routes.
|
*/

Route::middleware('auth:sanctum')->get('/user', function (\Illuminate\Http\Request $request) {
    return $request->user();
});

// CLI token (email + password → Sanctum token for mozia-cli)
Route::post('/cli/token', [CliAuthController::class, 'token'])
    ->middleware('throttle:5,1')
    ->name('api.cli.token');

// Revoke the presented CLI token (logout). Without it a token stayed valid until the next login.
Route::delete('/cli/token', [CliAuthController::class, 'revoke'])
    ->middleware('auth:sanctum')
    ->name('api.cli.token.revoke');

// Plugin marketplace catalog (public)
Route::get('/plugins', [\App\Http\Controllers\Api\PluginController::class, 'index'])
    ->name('api.plugins.index');

require __DIR__.'/platform.php';
