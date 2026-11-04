<?php

namespace Modules\Analytics\app\Http\Controllers;

use App\Http\Traits\ApiResponse;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Analytics\app\Http\Requests\StoreAnalyticRequest;
use Modules\Analytics\app\Services\AnalyticsService;
use Modules\Analytics\app\Transformers\AnalyticResource;
use Modules\Apps\app\Models\App;

class AnalyticsController extends Controller
{
    use ApiResponse;
    use AuthorizesRequests;

    public function __construct(
        protected AnalyticsService $analyticsService,
    ) {}

    /**
     * List analytics events for an app.
     *
     * GET /api/apps/{app}/analytics
     * Query: ?limit=20&skip=0&event=page_view (offset supported for backward compat)
     */
    public function index(Request $request, App $app): JsonResponse
    {
        $this->authorize('view', $app);

        $limit = (int) $request->query('limit', 20);
        $skip = (int) ($request->query('skip') ?? $request->query('offset', 0));
        $event = $request->query('event');

        $result = $this->analyticsService->listForApp(
            $app,
            $limit,
            $skip,
            is_string($event) ? $event : null,
        );

        return $this->paginatedResponse(
            AnalyticResource::collection($result['items']),
            $result['total'],
            $limit,
            $skip,
        );
    }

    /**
     * Track a new analytics event.
     *
     * POST /api/apps/{app}/analytics
     */
    public function store(StoreAnalyticRequest $request, App $app): JsonResponse
    {
        $this->authorize('view', $app);

        $analytic = $this->analyticsService->track($app, $request->validated());

        return $this->createdResponse(new AnalyticResource($analytic));
    }

    /**
     * Get event counts summary.
     *
     * GET /api/apps/{app}/analytics/summary
     */
    public function summary(App $app): JsonResponse
    {
        $this->authorize('view', $app);

        $counts = $this->analyticsService->getEventCounts($app);

        return $this->successResponse($counts);
    }
}
