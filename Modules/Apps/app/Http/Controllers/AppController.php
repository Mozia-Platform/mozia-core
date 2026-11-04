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
use Modules\Apps\app\Services\AppService;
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
     */
    public function store(StoreAppRequest $request): JsonResponse
    {
        $app = $this->appService->create(
            $request->user(),
            $request->validated(),
        );

        return $this->createdResponse(new AppResource($app));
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
