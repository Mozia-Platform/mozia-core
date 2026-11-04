<?php

namespace App\Http\Middleware;

use App\Support\AppContext;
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
 * Resolves the full AppContext (App + Principal + identity) for any route with {app}.
 *
 * Supports three auth methods (in order):
 * 1. X-Mozia-App-Key / X-Mozia-Api-Key header -> key principal
 * 2. X-Mozia-Session-Token header -> app_user principal
 * 3. Sanctum Bearer/cookie -> dashboard_user principal
 */
class ResolveAppContext
{
    public function __construct(
        protected AppSessionService $sessionService,
        protected AppKeyCapabilityRegistry $capabilities,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        /** @var App|null $app */
        $app = $request->route('app');

        if (! $app instanceof App) {
            return $this->reject('Application not found.', 404);
        }

        $sessionToken = $request->header('X-Mozia-Session-Token');
        if ($sessionToken) {
            return $this->authenticateWithSession($request, $next, $app, $sessionToken);
        }

        $appKeyHeader = $request->header('X-Mozia-App-Key') ?? $request->header('X-Mozia-Api-Key');
        if ($appKeyHeader) {
            return $this->authenticateWithKey($request, $next, $app, $appKeyHeader);
        }

        if (Auth::guard('sanctum')->check()) {
            return $this->authenticateWithSanctum($request, $next, $app);
        }

        return $this->reject('Unauthenticated.', 401);
    }

    protected function authenticateWithKey(Request $request, Closure $next, App $app, string $keyValue): Response
    {
        $keyHash = AppKey::hashKeyValue($keyValue);

        $appKey = AppKey::query()
            ->where('app_id', $app->id)
            ->where('key_hash', $keyHash)
            ->where('is_revoked', false)
            ->first();

        if (! $appKey) {
            $appKey = AppKey::query()
                ->where('app_id', $app->id)
                ->where('key_value', $keyValue)
                ->where('is_revoked', false)
                ->whereNull('key_hash')
                ->first();
        }

        if (! $appKey || $appKey->isExpired() || ! $this->capabilities->isCredentialType($appKey->key_type)) {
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

        $appKey->touchLastUsed();

        $principal = new PrincipalDTO(
            type: 'key',
            appId: $app->id,
            appKey: $appKey,
            scopes: $appKey->scopes ?? [],
            isMasterKey: $appKey->isMasterKey(),
        );

        $context = new AppContext(
            app: $app,
            principal: $principal,
            appKey: $appKey,
        );

        $this->setContext($request, $context);

        return $next($request);
    }

    protected function authenticateWithSession(Request $request, Closure $next, App $app, string $token): Response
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

        $context = new AppContext(
            app: $app,
            principal: $principal,
            appUser: $session->appUser,
        );

        $this->setContext($request, $context);
        $request->attributes->set('mozia_session', $session);

        return $next($request);
    }

    protected function authenticateWithSanctum(Request $request, Closure $next, App $app): Response
    {
        $user = Auth::guard('sanctum')->user();

        if (! $app->userBelongsToApp($user)) {
            return $this->reject('You do not have access to this application.', 403);
        }

        $principal = new PrincipalDTO(
            type: 'dashboard_user',
            appId: $app->id,
            dashboardUserId: $user->id,
        );

        $context = new AppContext(
            app: $app,
            principal: $principal,
        );

        $this->setContext($request, $context);

        return $next($request);
    }

    protected function setContext(Request $request, AppContext $context): void
    {
        $request->attributes->set('context', $context);
        $request->attributes->set('principal', $context->principal);
        $request->attributes->set('mozia_app', $context->app);

        if ($context->appKey) {
            $request->attributes->set('mozia_app_key', $context->appKey);
            $request->attributes->set('mozia_api_key', $context->appKey);
            $request->attributes->set('mozia_api_key_app', $context->app);
        }
    }

    protected function reject(string $message, int $status = 401): Response
    {
        $code = $status === 401 ? 'UNAUTHENTICATED' : 'FORBIDDEN';

        return response()->json([
            'success' => false,
            'message' => $message,
            'code' => $code,
        ], $status);
    }
}
