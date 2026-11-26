<?php

namespace Modules\Apps\app\Http\Controllers;

use App\Enums\AppKeyType;
use App\Http\Traits\ApiResponse;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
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
     * POST /api/apps/{app}/keys
     */
    public function store(GenerateAppKeyRequest $request, App $app): JsonResponse
    {
        $this->authorize('manageKeys', $app);

        $type = AppKeyType::from($request->validated('key_type'));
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
     * POST /api/apps/{app}/keys/{appKey}/revoke
     */
    public function revoke(App $app, AppKey $appKey): JsonResponse
    {
        $this->authorize('manageKeys', $app);

        if ($appKey->app_id !== $app->id) {
            return $this->notFoundResponse('Key not found for this app.');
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
     * POST /api/apps/{app}/keys/{appKey}/regenerate
     */
    public function regenerate(App $app, AppKey $appKey): JsonResponse
    {
        $this->authorize('manageKeys', $app);

        if ($appKey->app_id !== $app->id) {
            return $this->notFoundResponse('Key not found for this app.');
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
}
