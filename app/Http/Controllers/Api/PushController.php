<?php

namespace App\Http\Controllers\Api;

use App\Http\Traits\ApiResponse;
use App\Services\Push\NotificationService;
use App\Services\Push\PushPayload;
use App\Support\AppContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Modules\Apps\app\Models\App;

/**
 * Server-side push send (Push-04). Authorized by the `push.send` capability (keys) or the App
 * policy (dashboard) — a public/client key never holds `push.send`, so clients cannot send.
 *
 * Availability is now PER APP: {@see NotificationService::create()} throws PushUnavailableException
 * (501 PUSH_UNAVAILABLE) when the app has no enabled, configured provider for the targets — so an
 * app that has not configured Push keeps the previous disabled behavior.
 */
class PushController extends Controller
{
    use ApiResponse;

    public function __construct(
        protected NotificationService $notifications,
    ) {}

    /** POST /api/apps/{app}/push/send */
    public function send(Request $request, App $app): JsonResponse
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'body' => 'required|string|max:4096',
            'data' => 'nullable|array',
            // Targeting (choose one). Legacy `user_ids` is still accepted as app_user targeting.
            'installation_ids' => 'nullable|array',
            'installation_ids.*' => 'integer',
            'app_user_ids' => 'nullable|array',
            'app_user_ids.*' => 'integer',
            'user_ids' => 'nullable|array',
            'user_ids.*' => 'integer',
            'channels' => 'nullable|array',
            'channels.*' => 'string',
            'scheduled_at' => 'nullable|date',
            'idempotency_key' => 'nullable|string|max:255',
        ]);

        $target = $this->resolveTarget($validated);

        $payload = new PushPayload(
            title: $validated['title'],
            body: $validated['body'],
            data: $validated['data'] ?? [],
        );

        $context = AppContext::fromRequest($request);
        $scheduledAt = isset($validated['scheduled_at']) ? Carbon::parse($validated['scheduled_at']) : null;
        $idempotencyKey = $validated['idempotency_key'] ?? $request->header('Idempotency-Key');

        $notification = $this->notifications->create(
            app: $app,
            payload: $payload,
            target: $target,
            idempotencyKey: $idempotencyKey ?: null,
            scheduledAt: $scheduledAt,
            createdByType: $context?->isKey() ? 'key' : ($context?->isDashboardUser() ? 'dashboard' : null),
            createdById: ((string) ($context?->appKey?->id ?? '')) ?: null,
        );

        return $this->successResponse([
            'notification_id' => $notification->id,
            'status' => $notification->status,
            'scheduled_at' => $notification->scheduled_at?->toIso8601String(),
            'deliveries' => $notification->deliveries()->count(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array{mode: string, installation_ids?: array<int>, app_user_ids?: array<int>, channels?: array<string>}
     */
    private function resolveTarget(array $validated): array
    {
        if (! empty($validated['installation_ids'])) {
            return ['mode' => 'installation', 'installation_ids' => $validated['installation_ids']];
        }
        $appUserIds = $validated['app_user_ids'] ?? $validated['user_ids'] ?? [];
        if (! empty($appUserIds)) {
            return ['mode' => 'app_user', 'app_user_ids' => $appUserIds];
        }
        if (! empty($validated['channels'])) {
            return ['mode' => 'channel', 'channels' => $validated['channels']];
        }

        return ['mode' => 'all'];
    }
}
