<?php

namespace Modules\Apps\app\Http\Controllers;

use App\Http\Traits\ApiResponse;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Apps\app\Http\Requests\StoreAppRequest;
use Modules\Apps\app\Http\Requests\UpdateAppRequest;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Services\AppService;
use Modules\Apps\app\Transformers\AppKeyResource;
use Modules\Apps\app\Transformers\AppResource;

class AppController extends Controller
{
    use ApiResponse;
    use AuthorizesRequests;

    public function __construct(
        protected AppService $appService,
    ) {}

    /**
     * List all apps for the authenticated user.
     *
     * GET /api/apps
     * Query: ?limit=20&skip=0 (offset supported for backward compat)
     */
    public function index(Request $request): JsonResponse
    {
        $limit = (int) $request->query('limit', 20);
        $skip = (int) ($request->query('skip') ?? $request->query('offset', 0));

        $result = $this->appService->listForUser($request->user(), $limit, $skip);

        return $this->paginatedResponse(
            AppResource::collection($result['items']),
            $result['total'],
            $limit,
            $skip,
        );
    }

    /**
     * Create a new app.
     *
     * POST /api/apps
     *
     * The response carries the app's first keys under `initial_keys`, each with its raw
     * value. This is the only time those values are returned; listing keys later gives
     * metadata only.
     */
    public function store(StoreAppRequest $request): JsonResponse
    {
        $data = $request->validated();
        $data['with_server_key'] = $request->boolean('with_server_key');

        $result = $this->appService->provision($request->user(), $data);

        return $this->successResponse([
            ...(new AppResource($result['app']))->resolve($request),
            'initial_keys' => array_map(fn (AppKey $key): array => [
                'key' => (new AppKeyResource($key))->resolve($request),
                'raw_key' => $key->rawKey,
            ], $result['keys']),
            'warning' => 'Store these keys securely. They will not be shown again.',
        ], status: 201);
    }

    /**
     * Show a single app.
     *
     * GET /api/apps/{app}
     */
    public function show(App $app): JsonResponse
    {
        $this->authorize('view', $app);

        $app->loadCount(['collections', 'users', 'records', 'files']);

        return $this->resourceResponse(new AppResource($app));
    }

    /**
     * Update an app.
     *
     * PUT /api/apps/{app}
     */
    public function update(UpdateAppRequest $request, App $app): JsonResponse
    {
        $this->authorize('update', $app);

        $app = $this->appService->update($app, $request->validated());

        return $this->resourceResponse(new AppResource($app));
    }

    /**
     * Delete an app.
     *
     * DELETE /api/apps/{app}
     */
    public function destroy(App $app): JsonResponse
    {
        $this->authorize('delete', $app);

        $this->appService->delete($app);

        return $this->deletedResponse('App deleted successfully.');
    }
}
