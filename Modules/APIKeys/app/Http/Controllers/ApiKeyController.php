<?php

namespace Modules\APIKeys\app\Http\Controllers;

use App\Http\Traits\ApiResponse;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\APIKeys\app\Http\Requests\StoreApiKeyRequest;
use Modules\APIKeys\app\Models\ApiKey;
use Modules\APIKeys\app\Services\ApiKeyService;
use Modules\APIKeys\app\Transformers\ApiKeyResource;
use Modules\Apps\app\Models\App;

class ApiKeyController extends Controller
{
    use ApiResponse;
    use AuthorizesRequests;

    public function __construct(
        protected ApiKeyService $apiKeyService,
    ) {}

    /**
     * List API keys for an app.
     *
     * GET /api/apps/{app}/apikeys
     * Query: ?limit=20&offset=0
     */
    public function index(Request $request, App $app): JsonResponse
    {
        $this->authorize('update', $app);

        $limit = (int) $request->query('limit', 20);
        $offset = (int) $request->query('offset', 0);

        $result = $this->apiKeyService->listForApp($app, $limit, $offset);

        return $this->paginatedResponse(
            ApiKeyResource::collection($result['items']),
            $result['total'],
            $limit,
            $offset,
        );
    }

    /**
     * Generate a new API key.
     *
     * POST /api/apps/{app}/apikeys
     */
    public function store(StoreApiKeyRequest $request, App $app): JsonResponse
    {
        $this->authorize('update', $app);

        $key = $this->apiKeyService->generate($app, $request->validated());

        return $this->createdResponse(new ApiKeyResource($key));
    }

    /**
     * Revoke an API key.
     *
     * DELETE /api/apps/{app}/apikeys/{apikey}
     */
    public function destroy(App $app, ApiKey $apikey): JsonResponse
    {
        $this->authorize('update', $app);

        $this->apiKeyService->revoke($apikey);

        return $this->deletedResponse('API key revoked successfully.');
    }
}
