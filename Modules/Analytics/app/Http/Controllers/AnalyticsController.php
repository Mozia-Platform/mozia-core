<?php

namespace Modules\Analytics\app\Http\Controllers;

use App\Http\Traits\ApiResponse;
use App\Support\PrincipalDTO;
use Illuminate\Auth\Access\AuthorizationException;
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
     *
     * `limit` is clamped to 1..AnalyticsService::MAX_LIST_LIMIT and `skip` to 0 or more;
     * `meta.limit` and `meta.skip` report the values actually applied.
     */
    public function index(Request $request, App $app): JsonResponse
    {
        $this->authorizeAnalyticsRead($request, $app);

        $limit = AnalyticsService::clampListLimit((int) $request->query('limit', AnalyticsService::DEFAULT_LIST_LIMIT));
        $skip = max(0, (int) ($request->query('skip') ?? $request->query('offset', 0)));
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
     *
     * StoreAnalyticRequest authorizes (`analytics.write`; app users refused) before it
     * validates, and validates the event name and payload limits. See that class.
     */
    public function store(StoreAnalyticRequest $request, App $app): JsonResponse
    {
        $analytic = $this->analyticsService->track($app, $request->validated());

        return $this->createdResponse(new AnalyticResource($analytic));
    }

    /**
     * Get event counts summary.
     *
     * GET /api/apps/{app}/analytics/summary
     */
    public function summary(Request $request, App $app): JsonResponse
    {
        $this->authorizeAnalyticsRead($request, $app);

        $counts = $this->analyticsService->getEventCounts($app);

        return $this->successResponse($counts);
    }

    /**
     * MZ-2026-008 (module routes): reading an app's analytics needs `analytics.read`.
     *
     * The list and the summary authorized with `view`, which is membership: any member of
     * the app's dashboard read its events whatever their role, including a custom role
     * built without `analytics.read`. They now use the ability the export uses.
     *
     *  - App users never read the app's analytics. They are refused here by principal,
     *    not left to the policy, so a request that also carries a dashboard cookie cannot
     *    be answered for the dashboard user instead.
     *  - Keys: `mozia.app-auth` has already required `analytics.read` for these routes
     *    (AppKeyCapabilityRegistry, per-key scopes included); Gate::before answers the
     *    ability below for a key from the same registry.
     *  - Dashboard members need the `analytics.read` role permission (AppPolicy). Owners
     *    and the system roles admin, editor and viewer hold it.
     *
     * Writing events (`analytics.write`) grants nothing here.
     */
    protected function authorizeAnalyticsRead(Request $request, App $app): void
    {
        $principal = $request->attributes->get('principal');

        if (! $principal instanceof PrincipalDTO || $principal->isAppUser()) {
            throw new AuthorizationException;
        }

        $this->authorize('viewAnalytics', $app);
    }
}
