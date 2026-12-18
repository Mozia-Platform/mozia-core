<?php

namespace App\Http\Controllers\Pages;

use App\Http\Controllers\Api\DevtoolsController;
use App\Models\ApiRequestLog;
use App\Models\CloudFunction;
use App\Models\CloudHook;
use App\Models\Notification;
use App\Models\NotificationDelivery;
use App\Models\PushProviderConfig;
use App\Services\MonitoringService;
use App\Services\Push\PushDeliveryStatus;
use App\Services\Push\PushService;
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
use Modules\Apps\app\Transformers\InstallationResource;
use Modules\Apps\app\Transformers\PushProviderConfigResource;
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

        $user = request()->user();

        // Every block carries its own gate, so the page cannot offer more than the API grants under
        // the same ability (DATA-02). Provider management is the administrative `update` ability;
        // sending and history are the dedicated push permissions.
        $can = [
            'manageProviders' => $user?->can('update', $app) ?? false,
            'viewInstallations' => $user?->can('viewInstallations', $app) ?? false,
            'manageInstallations' => $user?->can('manageInstallations', $app) ?? false,
            'sendPush' => $user?->can('sendPush', $app) ?? false,
            'viewPush' => $user?->can('viewPush', $app) ?? false,
        ];

        $mayReadAppUsers = AppUserVisibility::mayRead($user, $app);

        // Installations are always visible here (the page gate is viewInstallations), and the
        // resource masks the device token to a short suffix -- the raw, send-capable token is never
        // sent to the browser.
        $installations = InstallationResource::collection(
            Installation::where('app_id', $app->id)
                ->with($mayReadAppUsers ? 'appUser:id,name,email' : 'appUser:id,name')
                ->orderByDesc('created_at')
                ->limit(100)
                ->get()
        );

        // Provider configuration (presence + non-secret metadata only) is gated on the same ability
        // the API requires to manage it; a user who cannot manage providers never receives their
        // metadata, and the encrypted credentials are never serialized by any path.
        $providers = $can['manageProviders']
            ? PushProviderConfigResource::collection(
                PushProviderConfig::where('app_id', $app->id)
                    ->orderBy('provider')->orderBy('environment')->get()
            )
            : PushProviderConfigResource::collection(collect());

        $notifications = $can['viewPush'] ? $this->recentPushNotifications($app) : [];

        return Inertia::render('apps/push/index', [
            'app' => new AppResource($app),
            'installations' => $installations,
            'providers' => $providers,
            'notifications' => $notifications,
            'stats' => $this->pushStats($app, $can['viewPush']),
            'pushAvailable' => app(PushService::class)->isAvailable(),
            'can' => $can,
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function recentPushNotifications(App $app): array
    {
        return Notification::where('app_id', $app->id)
            ->latest()
            ->limit(25)
            ->get()
            ->map(fn (Notification $n): array => [
                'id' => $n->id,
                'title' => $n->title,
                'status' => $n->status,
                'scheduled_at' => $n->scheduled_at?->toIso8601String(),
                'created_at' => $n->created_at?->toIso8601String(),
            ])
            ->all();
    }

    /**
     * Non-secret operational summary for the Overview. Provider availability is presence-only
     * (configured / enabled booleans) -- the same signal delivery uses to decide availability, with
     * no metadata or credentials -- so it is safe for anyone who can view the page. Delivery status
     * counts are gated on push-read.
     *
     * @return array<string, mixed>
     */
    private function pushStats(App $app, bool $viewPush): array
    {
        $byPushType = Installation::where('app_id', $app->id)
            ->selectRaw('push_type, count(*) as c')
            ->groupBy('push_type')
            ->pluck('c', 'push_type');

        $providerRows = PushProviderConfig::where('app_id', $app->id)
            ->get(['provider', 'enabled', 'credentials']);

        $availability = [];
        foreach (['fcm', 'apns'] as $provider) {
            $rows = $providerRows->where('provider', $provider);
            $availability[$provider] = [
                'configured' => $rows->contains(fn (PushProviderConfig $c): bool => $c->credentials !== [] && $c->credentials !== null),
                'enabled' => $rows->contains(fn (PushProviderConfig $c): bool => (bool) $c->enabled),
            ];
        }

        $stats = [
            'installations_total' => Installation::where('app_id', $app->id)->count(),
            'installations_by_push_type' => $byPushType,
            'provider_availability' => $availability,
            'dispatch_schedule_enabled' => (bool) config('mozia.push.dispatch_schedule', true),
        ];

        if ($viewPush) {
            $stats['delivery_status_counts'] = NotificationDelivery::where('app_id', $app->id)
                ->selectRaw('status, count(*) as c')
                ->groupBy('status')
                ->pluck('c', 'status');

            // Worker-health proxy: the oldest delivery still waiting to be sent. A growing age here
            // means the queue worker / cron reconciler is not draining -- shown without claiming any
            // real-time worker heartbeat.
            $oldest = NotificationDelivery::where('app_id', $app->id)
                ->whereIn('status', [
                    PushDeliveryStatus::Queued->value,
                    PushDeliveryStatus::Processing->value,
                    PushDeliveryStatus::RetryPending->value,
                ])
                ->min('created_at');
            $stats['oldest_pending_at'] = $oldest ? \Illuminate\Support\Carbon::parse($oldest)->toIso8601String() : null;
        }

        return $stats;
    }

    /**
     * Webhooks management page. Mirrors push(): a read-level gate gets you in, and every block
     * carries its own ability so the page never offers more than the API grants. The signing secret
     * is NEVER a page prop — it is revealed once, inline, by the create/rotate API calls the page
     * makes, and never re-serialized on reload.
     */
    public function webhooks(App $app): InertiaResponse
    {
        $this->authorize('viewWebhooks', $app);

        $user = request()->user();

        $can = [
            'manage' => $user?->can('manageWebhooks', $app) ?? false,
            'read' => $user?->can('viewWebhooks', $app) ?? false,
        ];

        // Subscriptions are only sent when the viewer may read them, and only ever as safeMetadata()
        // (no signing secret, by construction). Delivery history is loaded lazily per subscription
        // through the read-gated API, so the initial payload stays small.
        $subscriptions = $can['read']
            ? \App\Models\WebhookSubscription::where('app_id', $app->id)
                ->orderByDesc('id')
                ->limit(100)
                ->get()
                ->map(fn (\App\Models\WebhookSubscription $s): array => $s->safeMetadata())
                ->all()
            : [];

        // Collections for the optional per-collection event scope in the create/edit form.
        $collections = Collection::where('app_id', $app->id)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Collection $c): array => ['id' => $c->id, 'name' => $c->name])
            ->all();

        return Inertia::render('apps/webhooks/index', [
            'app' => new AppResource($app),
            'subscriptions' => $subscriptions,
            'collections' => $collections,
            'eventTypes' => \App\Enums\WebhookEventType::values(),
            'webhooksAvailable' => (bool) config('mozia.webhooks.available'),
            'can' => $can,
        ]);
    }

    /**
     * Lifecycle hooks management page (Core 1.5.0). Mirrors webhooks(): a read-level gate gets you
     * in, and every block carries its own ability so the page never offers more than the API grants.
     * The signing secret is NEVER a page prop — it is revealed once, inline, by the create/rotate API
     * calls the page makes, and never re-serialized on reload.
     */
    public function lifecycleHooks(App $app): InertiaResponse
    {
        $this->authorize('viewLifecycleHooks', $app);

        $user = request()->user();

        $can = [
            'manage' => $user?->can('manageLifecycleHooks', $app) ?? false,
            'read' => $user?->can('viewLifecycleHooks', $app) ?? false,
        ];

        // Hooks are only sent when the viewer may read them, and only ever as safeMetadata() (no
        // signing secret, by construction). Execution history is loaded lazily per hook through the
        // read-gated API, so the initial payload stays small.
        $hooks = $can['read']
            ? \App\Models\LifecycleHook::where('app_id', $app->id)
                ->orderByDesc('id')
                ->limit(100)
                ->get()
                ->map(fn (\App\Models\LifecycleHook $h): array => $h->safeMetadata())
                ->all()
            : [];

        // Collections for the optional per-collection scope in the create/edit form.
        $collections = Collection::where('app_id', $app->id)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Collection $c): array => ['id' => $c->id, 'name' => $c->name])
            ->all();

        return Inertia::render('apps/lifecycle-hooks/index', [
            'app' => new AppResource($app),
            'hooks' => $hooks,
            'collections' => $collections,
            'events' => \App\Enums\LifecycleHookEvent::values(),
            'lifecycleHooksAvailable' => (bool) config('mozia.lifecycle_hooks.available'),
            'can' => $can,
        ]);
    }

    /**
     * OSS Functions Runtime management page (Core 1.6.0). Mirrors lifecycleHooks(): a read-level gate
     * gets you in, and every block carries its own ability so the page never offers more than the API
     * grants. Function source and secret values are NEVER page props — source is deployed through the
     * API and secrets are write-only; the initial payload is safeMetadata() only.
     */
    public function functions(App $app): InertiaResponse
    {
        $this->authorize('viewFunctions', $app);

        $user = request()->user();

        $can = [
            'manage' => $user?->can('manageFunctions', $app) ?? false,
            'invoke' => $user?->can('invokeFunctions', $app) ?? false,
            'read' => $user?->can('viewFunctions', $app) ?? false,
        ];

        // Functions are only sent when the viewer may read them, and only ever as safeMetadata() (no
        // source, no secret values). Revisions and invocation history are loaded lazily per function
        // through the read-gated API, so the initial payload stays small.
        $functions = $can['read']
            ? \App\Models\MoziaFunction::where('app_id', $app->id)
                ->orderByDesc('id')
                ->limit(100)
                ->get()
                ->map(fn (\App\Models\MoziaFunction $f): array => $f->safeMetadata())
                ->all()
            : [];

        return Inertia::render('apps/functions/index', [
            'app' => new AppResource($app),
            'functions' => $functions,
            'functionsAvailable' => (bool) config('mozia.functions.available'),
            'can' => $can,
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
