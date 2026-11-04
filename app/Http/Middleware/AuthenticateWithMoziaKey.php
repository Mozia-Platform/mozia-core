<?php

namespace App\Http\Middleware;

use App\Support\PrincipalDTO;
use App\Support\Security\AppKeyCapabilityRegistry;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware for dashboard API routes that can authenticate via
 * X-Mozia-Api-Key header or Sanctum (Bearer / cookie).
 *
 * After Step 5 unification, this uses app_keys with types: admin, read, write.
 * Sets a PrincipalDTO on request attributes -- never calls Auth::setUser().
 */
class AuthenticateWithMoziaKey
{
    public function __construct(
        protected AppKeyCapabilityRegistry $capabilities,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $apiKeyHeader = $request->header('X-Mozia-Api-Key');

        if ($apiKeyHeader) {
            return $this->authenticateWithApiKey($request, $next, $apiKeyHeader);
        }

        if (Auth::guard('sanctum')->check()) {
            return $this->authenticateWithSanctum($request, $next);
        }

        return response()->json([
            'success' => false,
            'message' => 'Unauthenticated.',
            'code' => 'UNAUTHENTICATED',
        ], 401);
    }

    protected function authenticateWithApiKey(Request $request, Closure $next, string $apiKeyHeader): Response
    {
        $keyHash = AppKey::hashKeyValue($apiKeyHeader);

        $appKey = AppKey::query()
            ->where('key_hash', $keyHash)
            ->where('is_revoked', false)
            ->with('app.owner')
            ->first();

        // Fallback to plaintext comparison for pre-migration keys
        if (! $appKey) {
            $appKey = AppKey::query()
                ->where('key_value', $apiKeyHeader)
                ->where('is_revoked', false)
                ->whereNull('key_hash')
                ->with('app.owner')
                ->first();
        }

        if (! $appKey || $appKey->isExpired() || ! $this->capabilities->isCredentialType($appKey->key_type)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid or expired API key.',
                'code' => 'UNAUTHENTICATED',
            ], 401);
        }

        $appParam = $request->route('app');
        if ($appParam) {
            $appId = is_object($appParam) ? $appParam->id : (int) $appParam;
            if ($appKey->app_id !== $appId) {
                return response()->json([
                    'success' => false,
                    'message' => 'API key does not belong to this application.',
                    'code' => 'FORBIDDEN',
                ], 403);
            }
        }

        if (! $this->capabilities->allows($appKey, $request->route()?->getName(), $request->method())) {
            return response()->json([
                'success' => false,
                'message' => $this->capabilities->denialMessage(
                    $appKey,
                    $request->route()?->getName(),
                    $request->method(),
                ),
                'code' => 'FORBIDDEN',
            ], 403);
        }

        $appKey->touchLastUsed();

        $principal = new PrincipalDTO(
            type: 'key',
            appId: $appKey->app_id,
            appKey: $appKey,
            scopes: $appKey->scopes ?? [],
            isMasterKey: $appKey->isMasterKey(),
        );

        $request->attributes->set('principal', $principal);
        $request->attributes->set('mozia_api_key', $appKey);
        $request->attributes->set('mozia_api_key_app', $appKey->app);

        return $next($request);
    }

    protected function authenticateWithSanctum(Request $request, Closure $next): Response
    {
        $user = Auth::guard('sanctum')->user();

        if ($user === null) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated.',
                'code' => 'UNAUTHENTICATED',
            ], 401);
        }

        Auth::shouldUse('sanctum');
        $request->setUserResolver(static fn () => $user);

        $appParam = $request->route('app');

        if ($appParam instanceof App) {
            $app = $appParam;
        } elseif ($appParam !== null) {
            $app = is_numeric($appParam)
                ? App::find((int) $appParam)
                : App::query()->where('slug', $appParam)->first();
        } else {
            $app = null;
        }

        if ($app && ! $user->isSuperAdmin() && ! $app->userBelongsToApp($user)) {
            return response()->json([
                'success' => false,
                'message' => 'You do not have access to this application.',
                'code' => 'FORBIDDEN',
            ], 403);
        }

        if ($app) {
            $principal = new PrincipalDTO(
                type: 'dashboard_user',
                appId: $app->id,
                dashboardUserId: $user->id,
            );
            $request->attributes->set('principal', $principal);
        }

        return $next($request);
    }
}
