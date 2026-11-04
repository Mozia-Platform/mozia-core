<?php

namespace Modules\Apps\app\Http\Controllers;

use App\Http\Traits\ApiResponse;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Apps\app\Http\Requests\StoreInstallationRequest;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\Installation;
use Modules\Apps\app\Services\InstallationService;
use Modules\Apps\app\Transformers\InstallationResource;

class InstallationController extends Controller
{
    use ApiResponse;
    use AuthorizesRequests;

    public function __construct(
        protected InstallationService $installationService,
    ) {}

    /**
     * List installations for an app.
     *
     * GET /api/apps/{app}/installations
     */
    public function index(Request $request, App $app): JsonResponse
    {
        $this->authorize('viewInstallations', $app);

        $limit = (int) $request->query('limit', 50);
        $skip = (int) ($request->query('skip') ?? $request->query('offset', 0));

        $result = $this->installationService->listForApp($app, $limit, $skip);

        return $this->paginatedResponse(
            InstallationResource::collection($result['items']),
            $result['total'],
            $limit,
            $skip,
        );
    }

    /**
     * Register or update an installation.
     *
     * POST /api/apps/{app}/installations
     */
    public function store(StoreInstallationRequest $request, App $app): JsonResponse
    {
        $this->authorize('view', $app);

        $installation = $this->installationService->upsert($app, $request->validated());

        return $this->createdResponse(new InstallationResource($installation->load('appUser')));
    }

    /**
     * Delete an installation.
     *
     * DELETE /api/apps/{app}/installations/{installation}
     */
    public function destroy(App $app, Installation $installation): JsonResponse
    {
        $this->authorize('manageInstallations', $app);

        if ($installation->app_id !== $app->id) {
            return $this->notFoundResponse('Installation not found for this app.');
        }

        $this->installationService->delete($installation);

        return $this->deletedResponse('Installation removed successfully.');
    }
}
