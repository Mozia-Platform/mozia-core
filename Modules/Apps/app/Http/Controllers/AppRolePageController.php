<?php

namespace Modules\Apps\app\Http\Controllers;

use App\Enums\Permission;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Routing\Controller;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Services\AppRoleService;
use Modules\Apps\app\Transformers\AppResource;
use Modules\Apps\app\Transformers\AppRoleResource;

class AppRolePageController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        protected AppRoleService $roleService,
    ) {}

    /**
     * Display the role management page (Inertia page).
     */
    public function index(App $app): InertiaResponse
    {
        $this->authorize('manageRoles', $app);

        $roles = $this->roleService->listForApp($app);

        return Inertia::render('apps/roles/index', [
            'app' => new AppResource($app),
            'roles' => AppRoleResource::collection($roles),
            'availablePermissions' => Permission::grouped(),
        ]);
    }
}
