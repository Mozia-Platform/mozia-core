<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\Push\PushUnavailableException;
use App\Http\Traits\ApiResponse;
use App\Services\Push\PushPayload;
use App\Services\Push\PushService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Apps\app\Models\App;

class PushController extends Controller
{
    use ApiResponse;

    public function __construct(
        protected PushService $pushService,
    ) {}

    /**
     * POST /api/apps/{app}/push/send
     *
     * REL-06: answers 501 PUSH_UNAVAILABLE, before validation and before anything is
     * queued, while PushService has no provider that can deliver.
     */
    public function send(Request $request, App $app): JsonResponse
    {
        if (! $this->pushService->isAvailable()) {
            throw new PushUnavailableException;
        }

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'body' => 'required|string|max:4096',
            'data' => 'nullable|array',
            'user_ids' => 'nullable|array',
            'user_ids.*' => 'integer',
            'channels' => 'nullable|array',
            'channels.*' => 'string',
        ]);

        $payload = new PushPayload(
            title: $validated['title'],
            body: $validated['body'],
            data: $validated['data'] ?? [],
        );

        $userIds = $validated['user_ids'] ?? [];
        $channels = $validated['channels'] ?? [];

        if (! empty($userIds)) {
            $count = $this->pushService->sendToUsers($app, $payload, $userIds, $channels);
        } else {
            $count = $this->pushService->sendToAll($app, $payload);
        }

        return $this->successResponse([
            'queued' => $count,
            'message' => "{$count} push notification(s) queued.",
        ]);
    }
}
