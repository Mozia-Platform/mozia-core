<?php

namespace Modules\Apps\app\Http\Controllers;

use App\Http\Traits\ApiResponse;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Apps\app\Http\Requests\StoreAppSessionRequest;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Apps\app\Services\AppSessionService;
use Modules\Apps\app\Transformers\AppSessionResource;

class AppSessionController extends Controller
{
    use ApiResponse;
    use AuthorizesRequests;

    public function __construct(
        protected AppSessionService $sessionService,
    ) {}

    /**
     * List active sessions for an app.
     *
     * GET /api/apps/{app}/sessions
     */
    public function index(Request $request, App $app): JsonResponse
    {
        $this->authorize('viewSessions', $app);

        $limit = (int) $request->query('limit', 50);
        $skip = (int) ($request->query('skip') ?? $request->query('offset', 0));
        $activeOnly = $request->boolean('active_only', true);

        $result = $this->sessionService->listForApp($app, $limit, $skip, $activeOnly);

        return $this->paginatedResponse(
            AppSessionResource::collection($result['items']),
            $result['total'],
            $limit,
            $skip,
        );
    }

    /**
     * Create a new session.
     *
     * POST /api/apps/{app}/sessions
     */
    public function store(StoreAppSessionRequest $request, App $app): JsonResponse
    {
        $this->authorize('manageSessions', $app);

        $appUser = AppUser::query()
            ->where('id', $request->validated('app_user_id'))
            ->where('app_id', $app->id)
            ->firstOrFail();

        $session = $this->sessionService->create($app, $appUser, $request->validated());

        return $this->createdResponse(new AppSessionResource($session->load('appUser')));
    }

    /**
     * Revoke a session.
     *
     * POST /api/apps/{app}/sessions/{appSession}/revoke
     */
    public function revoke(App $app, AppSession $appSession): JsonResponse
    {
        $this->authorize('manageSessions', $app);

        if ($appSession->app_id !== $app->id) {
            return $this->notFoundResponse('Session not found for this app.');
        }

        $this->sessionService->revoke($appSession);

        return $this->deletedResponse('Session revoked successfully.');
    }
}
