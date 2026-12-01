<?php

use Illuminate\Support\Facades\Route;
use Modules\Apps\app\Http\Controllers\AppAuthController;
use Modules\Apps\app\Http\Controllers\AppController;
use Modules\Apps\app\Http\Controllers\AppKeyController;
use Modules\Apps\app\Http\Controllers\AppRoleController;
use Modules\Apps\app\Http\Controllers\AppSessionController;
use Modules\Apps\app\Http\Controllers\InstallationController;
use Modules\Apps\app\Http\Controllers\PushProviderConfigController;

/*
|--------------------------------------------------------------------------
| Per-App Authentication (public – no auth required, rate-limited)
|--------------------------------------------------------------------------
*/
Route::prefix('apps/{app}/auth')->group(function (): void {
    Route::post('/signup', [AppAuthController::class, 'signup'])
        ->middleware('throttle:app-signup')
        ->name('api.app-auth.signup');

    Route::post('/login', [AppAuthController::class, 'login'])
        ->middleware('throttle:app-login')
        ->name('api.app-auth.login');

    Route::post('/forgot-password', [AppAuthController::class, 'forgotPassword'])
        ->middleware('throttle:app-forgot-password')
        ->name('api.app-auth.forgot-password');

    Route::post('/reset-password', [AppAuthController::class, 'resetPassword'])
        ->middleware('throttle:app-reset-password')
        ->name('api.app-auth.reset-password');

    // Shares the app-login limiter: it is a login, it mints a session, it can create a
    // user, and it makes an outbound provider call per request. It was the only route in
    // this group with no throttle at all.
    Route::post('/social-login', [AppAuthController::class, 'socialLogin'])
        ->middleware('throttle:app-login')
        ->name('api.app-auth.social-login');

    Route::post('/verify-email', [AppAuthController::class, 'verifyEmail'])
        ->middleware('throttle:5,1')
        ->name('api.app-auth.verify-email');

    Route::post('/resend-verification', [AppAuthController::class, 'resendVerification'])
        ->middleware('throttle:5,1')
        ->name('api.app-auth.resend-verification');
});

/*
|--------------------------------------------------------------------------
| Per-App Authentication (requires Sanctum auth)
|--------------------------------------------------------------------------
*/
Route::middleware(['mozia.app-auth'])->prefix('apps/{app}/auth')->group(function (): void {
    Route::post('/logout', [AppAuthController::class, 'logout'])->name('api.app-auth.logout');
    Route::get('/me', [AppAuthController::class, 'me'])->name('api.app-auth.me');
});

/*
|--------------------------------------------------------------------------
| App Management API (requires Mozia API key or Sanctum)
|--------------------------------------------------------------------------
*/
Route::middleware(['mozia.api-key', 'mozia.scope'])->prefix('apps')->group(function (): void {
    Route::get('/', [AppController::class, 'index'])->name('api.apps.index');
    Route::post('/', [AppController::class, 'store'])->name('api.apps.store');
    Route::get('/{app}', [AppController::class, 'show'])->name('api.apps.show');
    Route::put('/{app}', [AppController::class, 'update'])->name('api.apps.update');
    Route::delete('/{app}', [AppController::class, 'destroy'])->name('api.apps.destroy');

    // Role management
    Route::get('/{app}/roles', [AppRoleController::class, 'index'])->name('api.roles.index');
    Route::post('/{app}/roles', [AppRoleController::class, 'store'])->name('api.roles.store');
    Route::get('/{app}/roles/{role}', [AppRoleController::class, 'show'])->name('api.roles.show');
    Route::put('/{app}/roles/{role}', [AppRoleController::class, 'update'])->name('api.roles.update');
    Route::delete('/{app}/roles/{role}', [AppRoleController::class, 'destroy'])->name('api.roles.destroy');

    // App keys (unified: SDK + dashboard)
    Route::get('/{app}/keys', [AppKeyController::class, 'index'])->name('api.app-keys.index');
    Route::post('/{app}/keys', [AppKeyController::class, 'store'])->name('api.app-keys.store');
    Route::post('/{app}/keys/{appKey}/revoke', [AppKeyController::class, 'revoke'])->name('api.app-keys.revoke');
    Route::post('/{app}/keys/{appKey}/regenerate', [AppKeyController::class, 'regenerate'])->name('api.app-keys.regenerate');

    // Sessions
    Route::get('/{app}/sessions', [AppSessionController::class, 'index'])->name('api.app-sessions.index');
    Route::post('/{app}/sessions', [AppSessionController::class, 'store'])->name('api.app-sessions.store');
    Route::post('/{app}/sessions/{appSession}/revoke', [AppSessionController::class, 'revoke'])->name('api.app-sessions.revoke');
    // Sign an app user out everywhere: every session they hold on this app.
    Route::post('/{app}/app-users/{appUser}/sessions/revoke', [AppSessionController::class, 'revokeAllForAppUser'])->name('api.app-users.sessions.revoke');

    // Installations
    Route::get('/{app}/installations', [InstallationController::class, 'index'])->name('api.installations.index');
    Route::post('/{app}/installations', [InstallationController::class, 'store'])->name('api.installations.store');
    Route::delete('/{app}/installations/{installation}', [InstallationController::class, 'destroy'])->name('api.installations.destroy');

    // Push provider configuration (Push-02) — write-only secrets; manage requires app-update
    // authority (dashboard) or the push.manage capability (keys).
    Route::get('/{app}/push/providers', [PushProviderConfigController::class, 'index'])->name('api.push.providers.index');
    Route::post('/{app}/push/providers', [PushProviderConfigController::class, 'store'])->name('api.push.providers.store');
    Route::put('/{app}/push/providers/{config}', [PushProviderConfigController::class, 'setEnabled'])->name('api.push.providers.update');
    Route::post('/{app}/push/providers/{config}/validate', [PushProviderConfigController::class, 'validateConfig'])->name('api.push.providers.validate');
    Route::delete('/{app}/push/providers/{config}', [PushProviderConfigController::class, 'destroy'])->name('api.push.providers.destroy');

    // Plugins (marketplace)
    Route::get('/{app}/plugins', [\App\Http\Controllers\Api\PluginController::class, 'indexForApp'])->middleware('mozia.log-request')->name('api.plugins.index-for-app');
    Route::post('/{app}/plugins', [\App\Http\Controllers\Api\PluginController::class, 'store'])->middleware('mozia.log-request')->name('api.plugins.store');
    Route::put('/{app}/plugins/{pluginId}', [\App\Http\Controllers\Api\PluginController::class, 'update'])->middleware('mozia.log-request')->name('api.plugins.update');
    Route::delete('/{app}/plugins/{pluginId}', [\App\Http\Controllers\Api\PluginController::class, 'destroy'])->middleware('mozia.log-request')->name('api.plugins.destroy');
});

/*
|--------------------------------------------------------------------------
| Per-App SDK Routes (requires App Key, Session Token, or Sanctum)
|
| Use these routes for SDK/Mobile access to app-scoped resources.
| The `mozia.app-auth` middleware validates one of:
|   1. X-Mozia-App-Key header → app_keys table
|   2. X-Mozia-Session-Token header → app_sessions table
|   3. Bearer token → Sanctum with app-scope check
|--------------------------------------------------------------------------
*/
Route::middleware(['mozia.throttle-unauthenticated', 'mozia.app-auth', 'mozia.scope', 'mozia.limit-size', 'mozia.throttle-sdk'])->prefix('apps/{app}')->group(function (): void {
    // SDK endpoints for collections, records, files, etc. will go here.

    // B2.1: self-service device installation for the authenticated app user (session-bound). No
    // server key, and no broad installations.* capability — the controller requires an app-user
    // session and scopes every action to it. The server/dashboard installation routes (under
    // mozia.api-key) are unchanged.
    Route::post('/me/installation', [\Modules\Apps\app\Http\Controllers\SelfInstallationController::class, 'store'])->name('api.me.installation.store');
    Route::patch('/me/installation', [\Modules\Apps\app\Http\Controllers\SelfInstallationController::class, 'update'])->name('api.me.installation.update');
    Route::delete('/me/installation', [\Modules\Apps\app\Http\Controllers\SelfInstallationController::class, 'destroy'])->name('api.me.installation.destroy');
});
