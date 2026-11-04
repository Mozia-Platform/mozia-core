<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\Realtime\SubscribeRealtimeRequest;
use App\Http\Requests\Realtime\UnsubscribeRealtimeRequest;
use App\Http\Traits\ApiResponse;
use App\Realtime\RealtimeCredentialReference;
use App\Realtime\RealtimePrincipalResolver;
use App\Realtime\RealtimeSubscription;
use App\Realtime\RealtimeSubscriptionManager;
use App\Support\AppContext;
use App\Support\PrincipalDTO;
use App\Support\Query\QueryDTO;
use App\Support\Query\RecordQueryParser;
use App\Support\Realtime\RealtimeAvailability;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Services\RecordAuthorizationService;

class RealtimeController extends Controller
{
    use ApiResponse;

    public function __construct(
        protected RealtimeSubscriptionManager $subscriptionManager,
        protected RecordQueryParser $queryParser,
        protected RealtimePrincipalResolver $principalResolver,
    ) {}

    /**
     * POST /api/apps/{app}/realtime/subscribe
     */
    public function subscribe(SubscribeRealtimeRequest $request, App $app): JsonResponse
    {
        // Before a channel exists. A deployment with no broadcast transport used to
        // answer 201 here and hand back a channel name that could never carry an event;
        // the client then sat on a healthy-looking subscription receiving silence, and
        // the only signal was a 503 from /broadcasting/auth one call later.
        //
        // The reason is operator configuration and does not go to the client: a public
        // app key is embedded in a web page, so this response is readable by anyone who
        // views source. It matches the wording BroadcastAuthController already uses.
        $unavailable = app(RealtimeAvailability::class)->unavailableReason();

        if ($unavailable !== null) {
            Log::warning('Realtime subscription refused: no transport', [
                'app_id' => $app->id,
                'reason' => $unavailable,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Realtime is not available on this deployment.',
                'code' => 'REALTIME_UNAVAILABLE',
            ], 503);
        }

        $validated = $request->validated();

        $collection = Collection::query()
            ->where('app_id', $app->id)
            ->where('name', $validated['collection'])
            ->first();

        if (! $collection) {
            return $this->notFoundResponse("Collection '{$validated['collection']}' not found.");
        }

        $principal = $this->resolvePrincipal($request, $app);

        // Subscriptions are opened by collection NAME, so without this an app user could
        // name a server-only collection and receive its events -- the record routes,
        // search and relation includes are all gated, and this was the way around them.
        // The message is identical to a collection that does not exist: a distinct error
        // would confirm the collection is there.
        if ($principal?->isAppUser() && ! $collection->appUserCan('read')) {
            return $this->notFoundResponse("Collection '{$validated['collection']}' not found.");
        }

        // Same for a public key: subscribing by name would otherwise be the way a client
        // key reaches a collection it cannot read over REST.
        if ($principal?->isKey() && ! app(RecordAuthorizationService::class)
            ->keyMayReadCollection($principal, $app, $collection)) {
            return $this->notFoundResponse("Collection '{$validated['collection']}' not found.");
        }
        $credential = RealtimeCredentialReference::fromRequest($request, $principal);
        $subscriptionId = RealtimeSubscriptionManager::generateId();
        $connectionId = $request->header('X-Connection-Id', $subscriptionId);

        if (! $this->subscriptionManager->connectionBelongsTo($connectionId, $credential)) {
            return $this->errorResponse('Connection belongs to a different authenticated principal.', status: 403);
        }

        if ($connectionId) {
            $maxPerConnection = config('mozia.realtime.max_subscriptions_per_connection', 50);
            $currentCount = $this->subscriptionManager->countForConnection($connectionId);
            if ($currentCount >= $maxPerConnection) {
                return response()->json([
                    'success' => false,
                    'message' => 'Rate limit exceeded',
                    'code' => 'RATE_LIMIT',
                    'errors' => ['realtime' => ["Maximum {$maxPerConnection} subscriptions per connection."]],
                ], 429);
            }
        }

        $conditions = [];
        $orders = [];
        if (! empty($validated['where']) || ! empty($validated['order'])) {
            $parsed = $this->queryParser->parseFromArray(
                $validated['where'] ?? null,
                $validated['order'] ?? null,
            );
            $conditions = $parsed->conditions;
            $orders = $parsed->orders;
        }

        $queryDto = new QueryDTO(
            conditions: $conditions,
            orders: $orders,
        );

        $subscription = new RealtimeSubscription(
            id: $subscriptionId,
            appId: $app->id,
            collectionId: $collection->id,
            connectionId: $connectionId,
            channelToken: RealtimeSubscriptionManager::generateChannelToken(),
            queryDto: $queryDto,
            credential: $credential,
            createdAt: now()->toISOString(),
        );

        if ($this->principalResolver->resolve($subscription) === null) {
            return $this->errorResponse('Realtime access is no longer authorized.', status: 403);
        }

        $this->subscriptionManager->subscribe($subscription);

        return $this->successResponse([
            'subscription_id' => $subscriptionId,
            'channel' => $subscription->privateChannelName(),
            'collection' => $collection->name,
        ], status: 201);
    }

    /**
     * POST /api/apps/{app}/realtime/unsubscribe
     */
    public function unsubscribe(UnsubscribeRealtimeRequest $request, App $app): JsonResponse
    {
        $validated = $request->validated();
        $credential = RealtimeCredentialReference::fromRequest($request, $this->resolvePrincipal($request, $app));

        $collection = Collection::query()
            ->where('app_id', $app->id)
            ->where('name', $validated['collection'])
            ->first();

        if (! $collection) {
            return $this->notFoundResponse("Collection '{$validated['collection']}' not found.");
        }

        $removed = $this->subscriptionManager->unsubscribe(
            $app->id,
            $collection->id,
            $validated['subscription_id'],
            $credential,
        );

        if (! $removed) {
            return $this->notFoundResponse('Subscription not found.');
        }

        return $this->successResponse(['message' => 'Unsubscribed successfully.']);
    }

    /**
     * POST /api/apps/{app}/realtime/heartbeat
     * Refresh connection TTL. Call periodically (e.g. every 60s) to keep connection alive.
     * Connection expires after 120s without heartbeat — self-healing on crash/network drop.
     * Header: X-Connection-Id (required)
     */
    public function heartbeat(Request $request, App $app): JsonResponse
    {
        $connectionId = $request->header('X-Connection-Id');

        if (! $connectionId) {
            return $this->errorResponse('X-Connection-Id header is required.', status: 422);
        }

        $credential = RealtimeCredentialReference::fromRequest($request, $this->resolvePrincipal($request, $app));
        $refreshed = $this->subscriptionManager->refreshConnectionTtl($connectionId, $credential);

        return $this->successResponse([
            'message' => $refreshed ? 'Heartbeat received.' : 'Connection not found or expired.',
            'active' => $refreshed,
        ]);
    }

    /**
     * POST /api/apps/{app}/realtime/disconnect
     * Call when client disconnects to remove all subscriptions for the connection.
     * Header: X-Connection-Id (required)
     */
    public function disconnect(Request $request, App $app): JsonResponse
    {
        $connectionId = $request->header('X-Connection-Id');

        if (! $connectionId) {
            return $this->errorResponse('X-Connection-Id header is required.', status: 422);
        }

        $credential = RealtimeCredentialReference::fromRequest($request, $this->resolvePrincipal($request, $app));
        $this->subscriptionManager->removeByConnection($connectionId, $credential);

        return $this->successResponse(['message' => 'Disconnected successfully.']);
    }

    protected function resolvePrincipal(Request $request, App $app): PrincipalDTO
    {
        $context = AppContext::fromRequest($request);
        if ($context?->principal) {
            return $context->principal;
        }

        $principal = $request->attributes->get('principal');
        if ($principal instanceof PrincipalDTO) {
            return $principal;
        }

        $user = $request->user();
        if ($user) {
            return new PrincipalDTO(
                type: 'dashboard_user',
                appId: $app->id,
                dashboardUserId: $user->id,
            );
        }

        abort(401, 'Unauthenticated.');
    }
}
