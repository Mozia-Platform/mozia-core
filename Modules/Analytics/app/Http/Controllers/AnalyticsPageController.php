<?php

namespace Modules\Analytics\app\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Routing\Controller;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Modules\Analytics\app\Services\AnalyticsService;
use Modules\Analytics\app\Transformers\AnalyticResource;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Transformers\AppResource;

class AnalyticsPageController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        protected AnalyticsService $analyticsService,
    ) {}

    /**
     * Display analytics dashboard for an app (Inertia page).
     *
     * MZ-2026-008: the page shows the app's recent events and counts, so it needs the
     * `analytics.read` role permission, as the API routes do; membership alone used to be
     * enough.
     */
    public function index(App $app): InertiaResponse
    {
        $this->authorize('viewAnalytics', $app);

        $eventCounts = $this->analyticsService->getEventCounts($app);
        $eventsOverTime = $this->analyticsService->getEventsOverTime($app, days: 7);
        $result = $this->analyticsService->listForApp($app, limit: 20);

        return Inertia::render('apps/analytics/index', [
            'app' => new AppResource($app),
            'eventCounts' => $eventCounts,
            'eventsOverTime' => $eventsOverTime,
            'recentEvents' => AnalyticResource::collection($result['items']),
        ]);
    }
}
