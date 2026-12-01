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

        $context = \App\Support\AppContext::fromRequest($request);
        $data = $request->validated();

        // Push-03: the owner is the AUTHENTICATED principal, never a request-supplied app_user_id.
        // An app-user session registers its OWN device; a trusted server/dashboard principal may
        // register on behalf of a validated app user (or an anonymous device = null).
        $appSessionId = null;
        $isAppUser = $context !== null && $context->isAppUser();
        if ($isAppUser) {
            $ownerAppUserId = $context->appUserId();
            // Link the device to the registering session so a per-device logout can detach it.
            $session = $request->attributes->get('mozia_session');
            $appSessionId = is_object($session) ? ($session->id ?? null) : null;
        } else {
            $ownerAppUserId = isset($data['app_user_id']) ? (int) $data['app_user_id'] : null;
        }
        unset($data['app_user_id']);

        // An app-user session registers only its OWN device and may never rebind a token owned by
        // another user (possession is not ownership). A trusted, capability-gated server/dashboard
        // principal may deliberately reassign a device as an explicit admin action.
        try {
            $installation = $this->installationService->register(
                $app,
                $data,
                $ownerAppUserId,
                $appSessionId,
                allowOwnerReassignment: ! $isAppUser,
            );
        } catch (\Modules\Apps\app\Exceptions\InstallationOwnershipConflictException $e) {
            return $this->errorResponse($e->getMessage(), [], 409, \Modules\Apps\app\Exceptions\InstallationOwnershipConflictException::ERROR_CODE);
        }

        return $this->createdResponse(new InstallationResource($installation->load('appUser')));
    }

    /**
     * Delete an installation.
     *
     * DELETE /api/apps/{app}/installations/{installation}
     */
    public function destroy(App $app, Installation $installation): JsonResponse
    {
        // Cross-app isolation first: an installation id from another app is simply not found.
        if ((int) $installation->app_id !== (int) $app->id) {
            return $this->notFoundResponse('Installation not found for this app.');
        }

        $context = \App\Support\AppContext::fromRequest(request());

        // Push-03: an app user may remove ONLY their own installation (ownership, not just id). A
        // mismatched id is reported as not found, never 403, so IDs cannot be probed. Trusted
        // server/dashboard principals need the manageInstallations authority to remove any device.
        if ($context !== null && $context->isAppUser()) {
            $appUserId = $context->appUserId();
            if ($appUserId === null || ! $this->installationService->isOwnedByAppUser($installation, $appUserId)) {
                return $this->notFoundResponse('Installation not found for this app.');
            }
        } else {
            $this->authorize('manageInstallations', $app);
        }

        $this->installationService->delete($installation);

        return $this->deletedResponse('Installation removed successfully.');
    }
}
