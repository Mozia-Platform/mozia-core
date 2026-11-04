<?php

namespace Modules\Apps\app\Http\Controllers;

use App\Http\Traits\ApiResponse;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Modules\Apps\app\Http\Requests\StoreAppRoleRequest;
use Modules\Apps\app\Http\Requests\UpdateAppRoleRequest;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppRole;
use Modules\Apps\app\Services\AppRoleService;
use Modules\Apps\app\Transformers\AppRoleResource;

class AppRoleController extends Controller
{
    use ApiResponse;
    use AuthorizesRequests;

    public function __construct(
        protected AppRoleService $roleService,
    ) {}

    /**
     * List all roles for an app.
     *
     * GET /api/apps/{app}/roles
     */
    public function index(App $app): JsonResponse
    {
        $this->authorize('manageRoles', $app);

        $roles = $this->roleService->listForApp($app);

        return $this->successResponse(AppRoleResource::collection($roles)->resolve());
    }

    /**
     * Create a new custom role.
     *
     * POST /api/apps/{app}/roles
     */
    public function store(StoreAppRoleRequest $request, App $app): JsonResponse
    {
        $this->authorize('manageRoles', $app);

        $role = $this->roleService->create($app, $request->validated());

        return $this->createdResponse(new AppRoleResource($role));
    }

    /**
     * Show a single role.
     *
     * GET /api/apps/{app}/roles/{role}
     */
    public function show(App $app, AppRole $role): JsonResponse
    {
        $this->authorize('manageRoles', $app);

        return $this->resourceResponse(new AppRoleResource($role));
    }

    /**
     * Update a role.
     *
     * PUT /api/apps/{app}/roles/{role}
     */
    public function update(UpdateAppRoleRequest $request, App $app, AppRole $role): JsonResponse
    {
        $this->authorize('manageRoles', $app);

        $role = $this->roleService->update($role, $request->validated());

        return $this->resourceResponse(new AppRoleResource($role));
    }

    /**
     * Delete a custom role. System roles cannot be deleted.
     *
     * DELETE /api/apps/{app}/roles/{role}
     */
    public function destroy(App $app, AppRole $role): JsonResponse
    {
        $this->authorize('manageRoles', $app);

        if ($role->is_system) {
            return $this->errorResponse('System roles cannot be deleted.', status: 422);
        }

        $this->roleService->delete($role);

        return $this->deletedResponse('Role deleted successfully.');
    }
}
