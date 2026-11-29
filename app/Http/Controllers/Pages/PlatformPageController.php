<?php

namespace App\Http\Controllers\Pages;

use App\Http\Controllers\Api\DevtoolsController;
use App\Models\ApiRequestLog;
use App\Models\CloudFunction;
use App\Models\CloudHook;
use App\Services\MonitoringService;
use App\Services\RealtimeMetricsService;
use App\Support\Security\AppUserVisibility;
use App\Support\Security\SensitiveDataRedactor;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Routing\Controller;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Modules\Analytics\app\Models\Analytic;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppUser;
use Modules\Apps\app\Models\Installation;
use Modules\Apps\app\Transformers\AppResource;
use Modules\Collections\app\Models\Collection;

class PlatformPageController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly SensitiveDataRedactor $redactor) {}

    public function overview(App $app): InertiaResponse
    {
        $this->authorize('view', $app);

        $app->loadCount(['collections', 'users', 'records', 'files']);
        $app->load('owner');

        return Inertia::render('apps/overview/index', [
            'app' => new AppResource($app),
            'stats' => [
                'collections_count' => $app->collections_count ?? 0,
                'records_count' => $app->records_count ?? 0,
                'files_count' => $app->files_count ?? 0,
                'app_users_count' => AppUser::where('app_id', $app->id)->count(),
                'installations_count' => Installation::where('app_id', $app->id)->count(),
                'cloud_functions_count' => CloudFunction::where('app_id', $app->id)->count(),
            ],
        ]);
    }

    public function users(App $app): InertiaResponse
    {
        // Its own capability. This page authorized `view`, which is bare membership, and
        // then served every end user's name and email address -- to a role holding no
        // permissions at all (RISK-20).
        $this->authorize('viewAppUsers', $app);

        $appUsers = AppUser::where('app_id', $app->id)
            // Named columns rather than the model: whatever is added to `app_users`
            // later does not join this payload by default.
            ->select(['id', 'app_id', 'name', 'email', 'email_verified_at', 'created_at'])
            ->orderByDesc('created_at')
            ->paginate(50);

        return Inertia::render('apps/users/index', [
            'app' => new AppResource($app),
            'appUsers' => $appUsers,
            'can' => [
                // "Sign out everywhere": the same gate as revoking a single session.
                'revokeSessions' => request()->user()?->can('manageSessions', $app) ?? false,
            ],
        ]);
    }

    public function realtime(App $app): InertiaResponse
    {
        $this->authorize('view', $app);

        $collections = Collection::where('app_id', $app->id)->get(['id', 'name']);

        return Inertia::render('apps/realtime/index', [
            'app' => new AppResource($app),
            'collections' => $collections,
        ]);
    }

    public function push(App $app): InertiaResponse
    {
        // Reaching this page is about installations, not about the roster -- AUTH-04
        // keeps those separate, so an operator who manages push does not acquire the
        // customer's address book on the way in.
        $this->authorize('viewInstallations', $app);

        $mayReadAppUsers = AppUserVisibility::mayRead(request()->user(), $app);

        $installations = Installation::where('app_id', $app->id)
            ->with($mayReadAppUsers ? 'appUser:id,name,email' : 'appUser:id,name')
            ->orderByDesc('created_at')
            ->limit(100)
            ->get();

        return Inertia::render('apps/push/index', [
            'app' => new AppResource($app),
            'installations' => $installations,
        ]);
    }

    public function cloudFunctions(App $app): InertiaResponse
    {
        $this->authorize('manageCloudCode', $app);

        $functions = CloudFunction::where('app_id', $app->id)
            ->orderByDesc('created_at')
            ->get();

        return Inertia::render('apps/cloud-code/functions/index', [
            'app' => new AppResource($app),
            'functions' => $functions,
        ]);
    }

    public function cloudHooks(App $app): InertiaResponse
    {
        $this->authorize('manageCloudCode', $app);

        $hooks = CloudHook::where('app_id', $app->id)
            ->orderByDesc('created_at')
            ->get();

        $collections = Collection::where('app_id', $app->id)->get(['id', 'name']);
        $functions = CloudFunction::where('app_id', $app->id)->where('active', true)->get(['name']);

        return Inertia::render('apps/cloud-code/hooks/index', [
            'app' => new AppResource($app),
            'hooks' => $hooks,
            'collections' => $collections,
            'functions' => $functions,
        ]);
    }

    public function queryPlayground(App $app): InertiaResponse
    {
        $this->authorize('viewDevtools', $app);

        $collections = Collection::where('app_id', $app->id)->get(['id', 'name']);

        return Inertia::render('apps/devtools/query-playground', [
            'app' => new AppResource($app),
            'collections' => $collections,
        ]);
    }

    public function realtimeTester(App $app): InertiaResponse
    {
        $this->authorize('viewDevtools', $app);

        $collections = Collection::where('app_id', $app->id)->get(['id', 'name']);

        return Inertia::render('apps/devtools/realtime-tester', [
            'app' => new AppResource($app),
            'collections' => $collections,
        ]);
    }

    public function eventLogs(App $app): InertiaResponse
    {
        $this->authorize('viewDevtools', $app);
        // The page lists the app's analytics events: the same data as GET /analytics,
        // which needs `analytics.read`. `devtools.read` alone does not grant it.
        $this->authorize('viewAnalytics', $app);

        $events = Analytic::where('app_id', $app->id)
            ->orderByDesc('created_at')
            ->limit(200)
            ->get()
            ->map(fn (Analytic $event): mixed => $this->redactor->redact($event->toArray()));

        return Inertia::render('apps/devtools/event-logs', [
            'app' => new AppResource($app),
            'events' => $events,
        ]);
    }

    public function timeTravel(App $app): InertiaResponse
    {
        $this->authorize('viewDevtools', $app);

        $collections = Collection::where('app_id', $app->id)->get(['id', 'name']);

        return Inertia::render('apps/devtools/time-travel', [
            'app' => new AppResource($app),
            'collections' => $collections,
        ]);
    }

    public function queryAnalyzer(App $app): InertiaResponse
    {
        $this->authorize('viewDevtools', $app);

        $collections = Collection::where('app_id', $app->id)->get(['id', 'name']);

        return Inertia::render('apps/devtools/query-analyzer', [
            'app' => new AppResource($app),
            'collections' => $collections,
        ]);
    }

    public function eventInspector(App $app): InertiaResponse
    {
        $this->authorize('viewDevtools', $app);

        $collections = Collection::where('app_id', $app->id)->get(['id', 'name']);

        return Inertia::render('apps/devtools/event-inspector', [
            'app' => new AppResource($app),
            'collections' => $collections,
        ]);
    }

    public function subscriptionVisualizer(App $app): InertiaResponse
    {
        $this->authorize('viewDevtools', $app);

        $collections = Collection::where('app_id', $app->id)->get(['id', 'name']);

        return Inertia::render('apps/devtools/subscription-visualizer', [
            'app' => new AppResource($app),
            'collections' => $collections,
        ]);
    }

    public function apiDebugger(App $app): InertiaResponse
    {
        $this->authorize('viewDevtools', $app);

        // Same contract as GET devtools/api-logs: bodies only for a reader who can read
        // all of the app's data anyway (DevtoolsController::canReadLoggedBodies).
        $showBodies = DevtoolsController::canReadLoggedBodies($app);

        $logs = ApiRequestLog::where('app_id', $app->id)
            ->orderByDesc('created_at')
            ->limit(DevtoolsController::MAX_LOG_LIMIT)
            ->get()
            ->map(fn (ApiRequestLog $log): array => DevtoolsController::presentLog($log, $this->redactor, $showBodies));

        return Inertia::render('apps/devtools/api-debugger', [
            'app' => new AppResource($app),
            'logs' => $logs,
        ]);
    }

    public function monitoring(App $app): InertiaResponse
    {
        $this->authorize('view', $app);

        $metrics = app(MonitoringService::class)->getMetrics($app);
        $realtimeMetrics = app(RealtimeMetricsService::class)->getMetrics($app);

        return Inertia::render('apps/monitoring/index', [
            'app' => new AppResource($app),
            'metrics' => $metrics,
            'realtime' => $realtimeMetrics,
        ]);
    }
}
