<?php

namespace App\Http\Controllers\Api;

use App\Http\Traits\ApiResponse;
use App\Models\Notification;
use App\Services\Push\NotificationService;
use App\Support\PrincipalDTO;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Apps\app\Models\App;

/**
 * Push-05: basic delivery history, cancellation and authorized manual retry. All reads/writes are
 * app-scoped; a notification id from another app is treated as not found.
 */
class NotificationController extends Controller
{
    use ApiResponse;
    use AuthorizesRequests;

    public function __construct(
        protected NotificationService $notifications,
    ) {}

    /**
     * Dashboard principals are gated by the App policy; key principals are gated by the
     * push.notifications.* capabilities in AuthenticateWithMoziaKey before reaching the method.
     * `read` covers history (index/show); `send` covers the mutating cancel/retry.
     */
    private function authorizeDashboard(Request $request, App $app, string $ability): void
    {
        // These routes do not run ResolveAppContext, so AppContext::fromRequest() is null here and
        // the dashboard gate must read the principal the auth middleware sets instead — otherwise a
        // dashboard member without push.read/push.send would bypass authorization entirely.
        $principal = $request->attributes->get('principal');
        if ($principal instanceof PrincipalDTO && $principal->isDashboardUser()) {
            $this->authorize($ability, $app);
        }
    }

    /** GET /api/apps/{app}/push/notifications */
    public function index(Request $request, App $app): JsonResponse
    {
        $this->authorizeDashboard($request, $app, 'viewPush');

        $limit = min(100, max(1, (int) $request->query('limit', 25)));

        $items = Notification::query()
            ->where('app_id', $app->id)
            ->latest()
            ->limit($limit)
            ->get()
            ->map(fn (Notification $n): array => $this->summary($n));

        return $this->successResponse($items);
    }

    /** GET /api/apps/{app}/push/notifications/{notification} */
    public function show(Request $request, App $app, Notification $notification): JsonResponse
    {
        $this->authorizeDashboard($request, $app, 'viewPush');
        $this->assertBelongs($app, $notification);

        $counts = $notification->deliveries()
            ->selectRaw('status, count(*) as c')
            ->groupBy('status')
            ->pluck('c', 'status');

        return $this->successResponse($this->summary($notification) + ['delivery_status_counts' => $counts]);
    }

    /** DELETE /api/apps/{app}/push/notifications/{notification} */
    public function cancel(Request $request, App $app, Notification $notification): JsonResponse
    {
        $this->authorizeDashboard($request, $app, 'sendPush');
        $this->assertBelongs($app, $notification);
        $cancelled = $this->notifications->cancel($notification);

        return $this->successResponse(['cancelled_deliveries' => $cancelled]);
    }

    /** POST /api/apps/{app}/push/notifications/{notification}/retry */
    public function retry(Request $request, App $app, Notification $notification): JsonResponse
    {
        $this->authorizeDashboard($request, $app, 'sendPush');
        $this->assertBelongs($app, $notification);
        $requeued = $this->notifications->retry($notification);

        return $this->successResponse(['requeued_deliveries' => $requeued]);
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(Notification $notification): array
    {
        return [
            'id' => $notification->id,
            'title' => $notification->title,
            'status' => $notification->status,
            'scheduled_at' => $notification->scheduled_at?->toIso8601String(),
            'created_at' => $notification->created_at?->toIso8601String(),
        ];
    }

    private function assertBelongs(App $app, Notification $notification): void
    {
        abort_if((int) $notification->app_id !== (int) $app->id, 404);
    }
}
