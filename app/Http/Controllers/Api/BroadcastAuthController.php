<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\Realtime\AuthorizeRealtimeChannelRequest;
use App\Realtime\RealtimeCredentialReference;
use App\Realtime\RealtimePrincipalResolver;
use App\Realtime\RealtimeSubscriptionManager;
use App\Support\PrincipalDTO;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Modules\Apps\app\Models\App;

class BroadcastAuthController extends Controller
{
    public function __construct(
        protected RealtimeSubscriptionManager $subscriptionManager,
        protected RealtimePrincipalResolver $principalResolver,
    ) {}

    public function auth(AuthorizeRealtimeChannelRequest $request, App $app): JsonResponse
    {
        $subscription = $this->subscriptionManager->findByPrivateChannel($request->validated('channel_name'));
        $principal = $request->attributes->get('principal');
        $connectionId = $request->header('X-Connection-Id');

        if ($subscription === null || ! $principal instanceof PrincipalDTO || ! is_string($connectionId)) {
            return $this->forbidden();
        }

        $requestCredential = RealtimeCredentialReference::fromRequest($request, $principal);
        $resolvedPrincipal = $this->principalResolver->resolve($subscription);

        if ($subscription->appId !== $app->id
            || ! hash_equals($subscription->connectionId, $connectionId)
            || ! $subscription->credential->equals($requestCredential)
            || $resolvedPrincipal === null) {
            if ($resolvedPrincipal === null) {
                $this->subscriptionManager->remove($subscription);
            }

            return $this->forbidden();
        }

        $connection = config('broadcasting.default');
        $config = config("broadcasting.connections.{$connection}");
        $secret = $config['secret'] ?? null;

        if (! is_string($secret) || $secret === '') {
            Log::warning('Broadcasting secret not configured for SDK auth');

            return response()->json([
                'success' => false,
                'message' => 'Broadcasting not configured',
                'code' => 'SERVICE_UNAVAILABLE',
            ], 503);
        }

        $key = $config['key'] ?? '';
        $socketId = $request->validated('socket_id');
        $channelName = $request->validated('channel_name');
        // Hex, not base64. The Pusher protocol -- which Reverb speaks and which every
        // Mozia SDK speaks -- defines the auth string as `key:hex(hmac_sha256)`. This
        // returned base64 of the raw HMAC, which a Pusher-protocol server rejects by
        // never completing the subscription: the client stays connected, reports no
        // error, and receives nothing. Every test until QA-01 used the `null`
        // broadcaster, so nothing exercised a real socket and the whole realtime
        // delivery path was silently dead.
        $signature = hash_hmac('sha256', "{$socketId}:{$channelName}", $secret);

        return response()->json(['auth' => $key.':'.$signature]);
    }

    protected function forbidden(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Realtime channel access denied.',
            'code' => 'FORBIDDEN',
        ], 403);
    }
}
