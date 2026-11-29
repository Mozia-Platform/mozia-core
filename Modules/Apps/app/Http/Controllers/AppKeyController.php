<?php

namespace Modules\Apps\app\Http\Controllers;

use App\Enums\AppKeyType;
use App\Http\Traits\ApiResponse;
use App\Support\PrincipalDTO;
use App\Support\Security\AppKeyCapabilityRegistry;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Modules\Apps\app\Exceptions\AppKeyStateException;
use Modules\Apps\app\Http\Requests\GenerateAppKeyRequest;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Services\AppKeyService;
use Modules\Apps\app\Transformers\AppKeyResource;

class AppKeyController extends Controller
{
    use ApiResponse;
    use AuthorizesRequests;

    public function __construct(
        protected AppKeyService $keyService,
        protected AppKeyCapabilityRegistry $capabilities,
    ) {}

    /**
     * List all keys for an app (secrets masked).
     *
     * Gated on `keys.manage`, like generate, rotate and revoke: names, hints and usage
     * of an app's keys are key-management data, not something every member needs. A
     * key principal is unaffected -- Gate::before decides it by the route's capability
     * (`keys.manage` in AppKeyCapabilityRegistry), whatever the ability named here.
     *
     * GET /api/apps/{app}/keys
     */
    public function index(Request $request, App $app): JsonResponse
    {
        $this->authorize('manageKeys', $app);

        $includeRevoked = $request->boolean('include_revoked', false);
        $limit = (int) $request->query('limit', 50);
        $skip = (int) ($request->query('skip') ?? $request->query('offset', 0));

        $result = $this->keyService->listForApp($app, $limit, $skip, $includeRevoked);

        return $this->paginatedResponse(
            AppKeyResource::collection($result['items']),
            $result['total'],
            $limit,
            $skip,
        );
    }

    /**
     * Generate a new key. Returns raw key value only this once.
     *
     * An API key may only create a key it could itself be: never a master key unless it
     * is one, never a capability it lacks, never a longer life than its own
     * (AppKeyCapabilityRegistry::issuanceDenial, MZ-2026-009). A dashboard member with
     * keys.manage creates every other type; a master key only as the owner, a member
     * of the system Admin role or a super admin (AppPolicy::manageMasterKeys).
     *
     * POST /api/apps/{app}/keys
     */
    public function store(GenerateAppKeyRequest $request, App $app): JsonResponse
    {
        $this->authorize('manageKeys', $app);

        $type = AppKeyType::from($request->validated('key_type'));

        $caller = $this->callingKey($request);
        if ($caller === null) {
            if (($denial = $this->memberMasterKeyDenial($request, $app, $type, 'create')) !== null) {
                return $this->forbiddenResponse($denial);
            }
        } else {
            $expiresAt = $request->validated('expires_at');
            $denial = $this->capabilities->issuanceDenial(
                $caller,
                $type,
                $request->validated('scopes'),
                $expiresAt !== null ? Carbon::parse($expiresAt) : null,
            );

            if ($denial !== null) {
                return $this->forbiddenResponse($denial);
            }
        }

        $result = $this->keyService->generate($app, $type, $request->validated());

        return $this->successResponse([
            'key' => (new AppKeyResource($result['key']))->resolve(),
            'raw_key' => $result['raw_key'],
            'warning' => 'Store this key securely. It will not be shown again.',
        ], status: 201);
    }

    /**
     * Revoke a key.
     *
     * An API key may only revoke a key whose every capability it holds, so a lesser key
     * cannot cut off a master key or a wider one (MZ-2026-009). A dashboard member
     * revokes a master key only under AppPolicy::manageMasterKeys.
     *
     * POST /api/apps/{app}/keys/{appKey}/revoke
     */
    public function revoke(Request $request, App $app, AppKey $appKey): JsonResponse
    {
        $this->authorize('manageKeys', $app);

        if ($appKey->app_id !== $app->id) {
            return $this->notFoundResponse('Key not found for this app.');
        }

        $caller = $this->callingKey($request);
        $denial = $caller !== null
            ? $this->capabilities->revocationDenial($caller, $appKey)
            : $this->memberMasterKeyDenial($request, $app, $appKey->key_type, 'revoke');
        if ($denial !== null) {
            return $this->forbiddenResponse($denial);
        }

        if ($appKey->is_revoked) {
            return $this->errorResponse('Key is already revoked.');
        }

        try {
            $revoked = $this->keyService->revoke($appKey);
        } catch (AppKeyStateException $e) {
            return $this->errorResponse($e->getMessage(), status: $e->status);
        }

        if (! $revoked) {
            // Revoked by a concurrent request between the check above and the lock.
            return $this->errorResponse('Key is already revoked.');
        }

        return $this->successResponse(null, status: 200);
    }

    /**
     * Regenerate a key (revoke old, create new). Returns raw key only this once.
     *
     * The caller receives a working copy of the key -- same type, scopes and expiry -- so
     * an API key may rotate only a key it could create (MZ-2026-009), and a dashboard
     * member rotates a master key only under AppPolicy::manageMasterKeys.
     *
     * POST /api/apps/{app}/keys/{appKey}/regenerate
     */
    public function regenerate(Request $request, App $app, AppKey $appKey): JsonResponse
    {
        $this->authorize('manageKeys', $app);

        if ($appKey->app_id !== $app->id) {
            return $this->notFoundResponse('Key not found for this app.');
        }

        $caller = $this->callingKey($request);
        if ($caller === null) {
            if (($denial = $this->memberMasterKeyDenial($request, $app, $appKey->key_type, 'rotate')) !== null) {
                return $this->forbiddenResponse($denial);
            }
        } elseif (! $appKey->isIdentifier()) {
            $denial = $this->capabilities->issuanceDenial(
                $caller,
                $appKey->key_type,
                $appKey->scopes,
                $appKey->expires_at,
                'rotate',
            );

            if ($denial !== null) {
                return $this->forbiddenResponse($denial);
            }
        }

        try {
            $result = $this->keyService->regenerate($appKey);
        } catch (AppKeyStateException $e) {
            return $this->errorResponse($e->getMessage(), status: $e->status);
        }

        return $this->successResponse([
            'key' => (new AppKeyResource($result['key']))->resolve(),
            'raw_key' => $result['raw_key'],
            'warning' => 'Store this key securely. It will not be shown again.',
        ]);
    }

    /**
     * Why a dashboard member (session, Sanctum or CLI token) may not create, rotate or
     * revoke a key of this type, or null when they may. Only a master key is limited
     * beyond keys.manage: see AppPolicy::manageMasterKeys.
     */
    protected function memberMasterKeyDenial(Request $request, App $app, AppKeyType $type, string $verb): ?string
    {
        if (! $type->bypassesAcl() || $request->user()?->can('manageMasterKeys', $app) === true) {
            return null;
        }

        return "Only the app owner or a member of the system Admin role can {$verb} a master key.";
    }

    /**
     * The API key this request authenticated with, or null for a dashboard member.
     */
    protected function callingKey(Request $request): ?AppKey
    {
        $principal = $request->attributes->get('principal');

        return $principal instanceof PrincipalDTO && $principal->isKey() ? $principal->appKey : null;
    }
}
