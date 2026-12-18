<?php

use App\Http\Controllers\Api\FunctionController;
use App\Http\Controllers\Api\LifecycleHookController;
use App\Http\Controllers\Api\WebhookController;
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

    // Webhooks (Core 1.4.0) — privileged management API. Key principals are gated by the
    // webhooks.read / webhooks.manage capabilities (registry); dashboard sessions by the App policy
    // in the controller. {webhook}/{delivery} are app-scoped by EnsureResourceBelongsToApp
    // (mozia.scope) and re-checked in the controller.
    Route::get('/{app}/webhooks', [WebhookController::class, 'index'])->name('api.webhooks.index');
    Route::post('/{app}/webhooks', [WebhookController::class, 'store'])->name('api.webhooks.store');
    Route::get('/{app}/webhooks/{webhook}', [WebhookController::class, 'show'])->name('api.webhooks.show');
    Route::patch('/{app}/webhooks/{webhook}', [WebhookController::class, 'update'])->name('api.webhooks.update');
    Route::post('/{app}/webhooks/{webhook}/enable', [WebhookController::class, 'enable'])->name('api.webhooks.enable');
    Route::post('/{app}/webhooks/{webhook}/disable', [WebhookController::class, 'disable'])->name('api.webhooks.disable');
    Route::post('/{app}/webhooks/{webhook}/rotate-secret', [WebhookController::class, 'rotateSecret'])->name('api.webhooks.rotate');
    Route::delete('/{app}/webhooks/{webhook}', [WebhookController::class, 'destroy'])->name('api.webhooks.destroy');
    Route::get('/{app}/webhooks/{webhook}/deliveries', [WebhookController::class, 'deliveries'])->name('api.webhooks.deliveries');
    Route::get('/{app}/webhooks/{webhook}/deliveries/{delivery}', [WebhookController::class, 'showDelivery'])->name('api.webhooks.deliveries.show');
    Route::post('/{app}/webhooks/{webhook}/deliveries/{delivery}/retry', [WebhookController::class, 'retryDelivery'])->name('api.webhooks.deliveries.retry');
    Route::post('/{app}/webhooks/{webhook}/test', [WebhookController::class, 'test'])->name('api.webhooks.test');

    // Lifecycle hooks (Core 1.5.0) — privileged management API. Key principals are gated by the
    // lifecycle_hooks.read / lifecycle_hooks.manage capabilities (registry); dashboard sessions by
    // the App policy in the controller. {lifecycleHook} is app-scoped by EnsureResourceBelongsToApp
    // (mozia.scope) and re-checked in the controller. The signing secret is revealed exactly once on
    // create and rotate-secret and never by any read.
    Route::get('/{app}/lifecycle-hooks', [LifecycleHookController::class, 'index'])->name('api.lifecycle-hooks.index');
    Route::post('/{app}/lifecycle-hooks', [LifecycleHookController::class, 'store'])->name('api.lifecycle-hooks.store');
    Route::get('/{app}/lifecycle-hooks/{lifecycleHook}', [LifecycleHookController::class, 'show'])->name('api.lifecycle-hooks.show');
    Route::patch('/{app}/lifecycle-hooks/{lifecycleHook}', [LifecycleHookController::class, 'update'])->name('api.lifecycle-hooks.update');
    Route::post('/{app}/lifecycle-hooks/{lifecycleHook}/activate', [LifecycleHookController::class, 'activate'])->name('api.lifecycle-hooks.activate');
    Route::post('/{app}/lifecycle-hooks/{lifecycleHook}/deactivate', [LifecycleHookController::class, 'deactivate'])->name('api.lifecycle-hooks.deactivate');
    Route::post('/{app}/lifecycle-hooks/{lifecycleHook}/rotate-secret', [LifecycleHookController::class, 'rotateSecret'])->name('api.lifecycle-hooks.rotate');
    Route::delete('/{app}/lifecycle-hooks/{lifecycleHook}', [LifecycleHookController::class, 'destroy'])->name('api.lifecycle-hooks.destroy');
    Route::get('/{app}/lifecycle-hooks/{lifecycleHook}/executions', [LifecycleHookController::class, 'executions'])->name('api.lifecycle-hooks.executions');
    Route::post('/{app}/lifecycle-hooks/{lifecycleHook}/test', [LifecycleHookController::class, 'test'])->name('api.lifecycle-hooks.test');

    // OSS Functions Runtime (Core 1.6.0) — privileged management + invocation API. SEPARATE subsystem
    // from the disabled in-process CloudCode (untouched). Key principals are gated by functions.read /
    // functions.manage / functions.invoke capabilities (registry); dashboard sessions by the App policy
    // in the controller. {function}/{invocation} are app-scoped (mozia.scope) and re-checked in the
    // controller. Functions execute OUT-OF-PROCESS in an isolated sandbox; activation + invocation are
    // fail-closed unless a policy-approved isolation provider is available.
    Route::get('/{app}/functions', [FunctionController::class, 'index'])->name('api.functions.index');
    Route::post('/{app}/functions', [FunctionController::class, 'store'])->name('api.functions.store');
    Route::get('/{app}/functions/{function}', [FunctionController::class, 'show'])->name('api.functions.show');
    Route::patch('/{app}/functions/{function}', [FunctionController::class, 'update'])->name('api.functions.update');
    Route::delete('/{app}/functions/{function}', [FunctionController::class, 'destroy'])->name('api.functions.destroy');
    Route::post('/{app}/functions/{function}/revisions', [FunctionController::class, 'deployRevision'])->name('api.functions.revisions.deploy');
    Route::get('/{app}/functions/{function}/revisions', [FunctionController::class, 'revisions'])->name('api.functions.revisions.index');
    Route::post('/{app}/functions/{function}/activate', [FunctionController::class, 'activate'])->name('api.functions.activate');
    Route::post('/{app}/functions/{function}/deactivate', [FunctionController::class, 'deactivate'])->name('api.functions.deactivate');
    Route::put('/{app}/functions/{function}/secrets/{name}', [FunctionController::class, 'setSecret'])->name('api.functions.secrets.set');
    Route::delete('/{app}/functions/{function}/secrets/{name}', [FunctionController::class, 'deleteSecret'])->name('api.functions.secrets.delete');
    // NOTE: invoke is registered under the mozia.app-auth stack below (one route, all principal types).
    Route::get('/{app}/functions/{function}/invocations', [FunctionController::class, 'invocations'])->name('api.functions.invocations.index');
    Route::get('/{app}/functions/{function}/invocations/{invocation}', [FunctionController::class, 'invocation'])->name('api.functions.invocations.show');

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

    // Functions Runtime (Core 1.6.0): the ONE invoke route, under the app-user session stack which
    // authenticates all principal types — server/app keys (capability `functions.invoke`, enforced by
    // AuthenticateAppUser via the registry), dashboard sessions (Sanctum), and app users (session
    // token). Per-principal authorization (incl. the M3 app-user opt-in + per-function allow-list) is
    // enforced in FunctionController::authorizeInvoke. Never public. (Same pattern as the record routes.)
    Route::post('/functions/{function}/invoke', [FunctionController::class, 'invoke'])->name('api.functions.invoke');
});
