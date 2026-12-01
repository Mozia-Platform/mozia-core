<?php

namespace App\Http\Controllers\Api;

use App\Http\Traits\ApiResponse;
use App\Services\Push\NotificationService;
use App\Services\Push\PushPayload;
use App\Support\PrincipalDTO;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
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
    use AuthorizesRequests;

    public function __construct(
        protected NotificationService $notifications,
    ) {}

    /** POST /api/apps/{app}/push/send */
    public function send(Request $request, App $app): JsonResponse
    {
        // Dashboard principals are gated by the App policy here; key principals are gated by the
        // push.send capability in AuthenticateWithMoziaKey (capability registry) before reaching
        // this method. Without this check a bare app member could send from the Dashboard session
        // even with no push permission (the key path already enforced it, the session path did not).
        //
        // The principal is read from the request attribute AuthenticateWithMoziaKey sets; these
        // routes do not run ResolveAppContext, so AppContext::fromRequest() would be null here and
        // the dashboard gate would silently never fire.
        $principal = $request->attributes->get('principal');
        $principal = $principal instanceof PrincipalDTO ? $principal : null;
        if ($principal?->isDashboardUser()) {
            $this->authorize('sendPush', $app);
        }

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'body' => 'required|string|max:4096',
            'data' => 'nullable|array',
            // Targeting is EXPLICIT (B2.1). Choose exactly one of installation_ids / app_user_ids /
            // channels, or set broadcast=true. An empty array is rejected (min:1) rather than
            // silently meaning "everyone". Legacy `user_ids` is still accepted as app_user targeting.
            'broadcast' => 'nullable|boolean',
            'installation_ids' => 'nullable|array|min:1',
            'installation_ids.*' => 'integer',
            'app_user_ids' => 'nullable|array|min:1',
            'app_user_ids.*' => 'integer',
            'user_ids' => 'nullable|array|min:1',
            'user_ids.*' => 'integer',
            'channels' => 'nullable|array|min:1',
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

        $scheduledAt = isset($validated['scheduled_at']) ? Carbon::parse($validated['scheduled_at']) : null;
        $idempotencyKey = $validated['idempotency_key'] ?? $request->header('Idempotency-Key');

        $notification = $this->notifications->create(
            app: $app,
            payload: $payload,
            target: $target,
            idempotencyKey: $idempotencyKey ?: null,
            scheduledAt: $scheduledAt,
            createdByType: $principal?->isKey() ? 'key' : ($principal?->isDashboardUser() ? 'dashboard' : null),
            createdById: ((string) ($principal?->appKey?->id ?? '')) ?: null,
        );

        return $this->successResponse([
            'notification_id' => $notification->id,
            'status' => $notification->status,
            'scheduled_at' => $notification->scheduled_at?->toIso8601String(),
            'deliveries' => $notification->deliveries()->count(),
        ]);
    }

    /**
     * Resolve EXACTLY ONE explicit target, or an explicitly-requested broadcast. There is no
     * implicit "send to everyone": a request with no target and no broadcast is rejected, as is a
     * broadcast combined with any other mode, or more than one targeting mode at once (B2.1). The
     * empty-array case was already rejected by validation (min:1).
     *
     * @param  array<string, mixed>  $validated
     * @return array{mode: string, installation_ids?: array<int>, app_user_ids?: array<int>, channels?: array<string>}
     */
    private function resolveTarget(array $validated): array
    {
        $broadcast = (bool) ($validated['broadcast'] ?? false);
        $appUserIds = $validated['app_user_ids'] ?? $validated['user_ids'] ?? [];

        $modes = [];
        if (! empty($validated['installation_ids'])) {
            $modes[] = 'installation';
        }
        if (! empty($appUserIds)) {
            $modes[] = 'app_user';
        }
        if (! empty($validated['channels'])) {
            $modes[] = 'channel';
        }

        if ($broadcast && $modes !== []) {
            abort(422, 'broadcast cannot be combined with installation, app-user or channel targeting.');
        }
        if (! $broadcast && $modes === []) {
            abort(422, 'A target is required: set installation_ids, app_user_ids, channels, or broadcast=true.');
        }
        if (count($modes) > 1) {
            abort(422, 'Choose exactly one targeting mode (installation_ids, app_user_ids or channels).');
        }

        if ($broadcast) {
            return ['mode' => 'all'];
        }
        if (! empty($validated['installation_ids'])) {
            return ['mode' => 'installation', 'installation_ids' => $validated['installation_ids']];
        }
        if (! empty($appUserIds)) {
            return ['mode' => 'app_user', 'app_user_ids' => $appUserIds];
        }

        return ['mode' => 'channel', 'channels' => $validated['channels']];
    }
}
