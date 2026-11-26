<?php

namespace App\Http\Middleware;

use App\Support\PrincipalDTO;
use App\Support\Security\AppKeyCapabilityRegistry;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Services\AppSessionService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware for per-App SDK routes.
 *
 * Supports three authentication methods (in order):
 * 1. X-Mozia-App-Key header → validates against app_keys, sets PrincipalDTO
 * 2. X-Mozia-Session-Token header → validates an active AppSession
 * 3. Bearer token → Sanctum for dashboard users with app-scope check
 *
 * Sets a PrincipalDTO on request attributes -- never calls Auth::setUser().
 */
class AuthenticateAppUser
{
    public function __construct(
        protected AppSessionService $sessionService,
        protected AppKeyCapabilityRegistry $capabilities,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $appParam = $request->route('app');

        $app = $appParam instanceof App
            ? $appParam
            : (is_numeric($appParam)
                ? App::find((int) $appParam)
                : ($appParam ? App::query()->where('slug', $appParam)->first() : null));

        if (! $app instanceof App) {
            return $this->reject('Application not found.', 404);
        }

        $sessionToken = $request->header('X-Mozia-Session-Token');
        if ($sessionToken) {
            return $this->authenticateWithSessionToken($request, $next, $app, $sessionToken);
        }

        $appKeyHeader = $request->header('X-Mozia-App-Key') ?? $request->header('X-Mozia-Api-Key');
        if ($appKeyHeader) {
            return $this->authenticateWithAppKey($request, $next, $app, $appKeyHeader);
        }

        if (Auth::guard('sanctum')->check()) {
            $user = Auth::guard('sanctum')->user();

            if (! $user->isSuperAdmin() && ! $app->userBelongsToApp($user)) {
                return $this->reject('You do not have access to this application.', 403);
            }

            Auth::shouldUse('sanctum');
            $request->setUserResolver(static fn () => $user);

            $principal = new PrincipalDTO(
                type: 'dashboard_user',
                appId: $app->id,
                dashboardUserId: $user->id,
            );

            $request->attributes->set('principal', $principal);
            $request->attributes->set('mozia_app', $app);

            return $next($request);
        }

        return $this->reject('Unauthenticated.', 401);
    }

    protected function authenticateWithAppKey(Request $request, Closure $next, App $app, string $keyValue): Response
    {
        $keyHash = AppKey::hashKeyValue($keyValue);

        $appKey = AppKey::query()
            ->where('app_id', $app->id)
            ->where('key_hash', $keyHash)
            ->where('is_revoked', false)
            ->first();

        // Fallback to plaintext for pre-migration keys
        if (! $appKey) {
            $appKey = AppKey::query()
                ->where('app_id', $app->id)
                ->where('key_value', $keyValue)
                ->where('is_revoked', false)
                ->whereNull('key_hash')
                ->first();
        }

        if (! $appKey) {
            $otherAppKey = AppKey::query()
                ->where('key_hash', $keyHash)
                ->where('is_revoked', false)
                ->first();
            if (! $otherAppKey) {
                $otherAppKey = AppKey::query()
                    ->where('key_value', $keyValue)
                    ->where('is_revoked', false)
                    ->whereNull('key_hash')
                    ->first();
            }
            if ($otherAppKey && $otherAppKey->app_id !== $app->id) {
                return $this->reject('API key does not belong to this application.', 403);
            }

            return $this->reject('Invalid or expired app key.', 401);
        }

        if ($appKey->isExpired() || ! $this->capabilities->isCredentialType($appKey->key_type)) {
            return $this->reject('Invalid or expired app key.', 401);
        }

        if (! $this->capabilities->allows($appKey, $request->route()?->getName(), $request->method())) {
            return $this->reject(
                $this->capabilities->denialMessage(
                    $appKey,
                    $request->route()?->getName(),
                    $request->method(),
                ),
                403,
            );
        }

        $principal = new PrincipalDTO(
            type: 'key',
            appId: $app->id,
            appKey: $appKey,
            scopes: $appKey->scopes ?? [],
            isMasterKey: $appKey->isMasterKey(),
        );

        $request->attributes->set('principal', $principal);
        $request->attributes->set('mozia_app', $app);
        // Throttled: writes at most once per AppKey::LAST_USED_RESOLUTION_SECONDS per key.
        $appKey->markUsed();

        $request->attributes->set('mozia_app_key', $appKey);
        $request->attributes->set('mozia_api_key', $appKey);

        return $next($request);
    }

    protected function authenticateWithSessionToken(Request $request, Closure $next, App $app, string $token): Response
    {
        $session = $this->sessionService->validateToken($token);

        if (! $session || $session->app_id !== $app->id) {
            return $this->reject('Invalid or expired session.', 401);
        }

        $principal = new PrincipalDTO(
            type: 'app_user',
            appId: $app->id,
            appUserId: $session->app_user_id,
        );

        $request->attributes->set('principal', $principal);
        $request->attributes->set('mozia_app', $app);
        $request->attributes->set('mozia_session', $session);

        return $next($request);
    }

    protected function reject(string $message, int $status = 401): Response
    {
        $code = match ($status) {
            401 => 'UNAUTHENTICATED',
            403 => 'FORBIDDEN',
            404 => 'NOT_FOUND',
            default => 'ERROR',
        };

        return response()->json([
            'success' => false,
            'message' => $message,
            'code' => $code,
        ], $status);
    }
}
