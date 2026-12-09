<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\StoreWebhookSubscriptionRequest;
use App\Http\Requests\UpdateWebhookSubscriptionRequest;
use App\Http\Resources\WebhookDeliveryResource;
use App\Http\Resources\WebhookSubscriptionResource;
use App\Http\Traits\ApiResponse;
use App\Models\WebhookDelivery;
use App\Models\WebhookSubscription;
use App\Services\Webhooks\Subscription\WebhookSubscriptionService;
use App\Support\PrincipalDTO;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Apps\app\Models\App;

/**
 * Privileged webhook management API (Core 1.4.0). Subscription CRUD, enable/disable, secret
 * rotation, delivery history and manual retry, and a synthetic test delivery.
 *
 * Authorization is layered. Key principals are gated by the webhooks.read / webhooks.manage
 * capabilities in {@see \App\Http\Middleware\AuthenticateWithMoziaKey} (capability registry) before
 * a method runs — a public/client key holds neither capability, so it never reaches here. Dashboard
 * (session) principals pass that middleware on app membership alone, so each method re-gates them
 * with the App policy, reading the principal from the request attribute the auth middleware set.
 *
 * These routes do not run ResolveAppContext, so AppContext::fromRequest() would be null here; the
 * past push authz gap was exactly this — a dashboard member with no permission slipping through
 * because the gate keyed off a null AppContext. Reading the PrincipalDTO from the request attribute
 * closes it. Every query is scoped to the route {app}, and a cross-app subscription or delivery id
 * is treated as not found.
 */
class WebhookController extends Controller
{
    use ApiResponse;
    use AuthorizesRequests;

    public function __construct(
        private readonly WebhookSubscriptionService $subscriptions,
    ) {}

    /** GET /api/apps/{app}/webhooks */
    public function index(Request $request, App $app): JsonResponse
    {
        $this->authorizeDashboard($request, $app, 'viewWebhooks');

        [$limit, $skip] = $this->pagination($request);

        $query = WebhookSubscription::query()->where('app_id', $app->id)->latest('id');
        $total = (clone $query)->count();

        $items = $query->skip($skip)->take($limit)->get();

        return $this->paginatedResponse(
            WebhookSubscriptionResource::collection($items),
            $total,
            $limit,
            $skip,
        );
    }

    /** POST /api/apps/{app}/webhooks — returns the one-time signing secret. */
    public function store(StoreWebhookSubscriptionRequest $request, App $app): JsonResponse
    {
        $this->authorizeDashboard($request, $app, 'manageWebhooks');

        $result = $this->subscriptions->create($app, $request->validated(), $this->principal($request));

        return $this->successResponse([
            'subscription' => $result['subscription']->safeMetadata(),
            // Revealed exactly once, at creation. It is never returned by any read endpoint.
            'signing_secret' => $result['signing_secret'],
        ], status: 201);
    }

    /** GET /api/apps/{app}/webhooks/{webhook} */
    public function show(Request $request, App $app, WebhookSubscription $webhook): JsonResponse
    {
        $this->authorizeDashboard($request, $app, 'viewWebhooks');
        $this->assertBelongs($app, $webhook);

        return $this->resourceResponse(new WebhookSubscriptionResource($webhook));
    }

    /** PATCH /api/apps/{app}/webhooks/{webhook} */
    public function update(UpdateWebhookSubscriptionRequest $request, App $app, WebhookSubscription $webhook): JsonResponse
    {
        $this->authorizeDashboard($request, $app, 'manageWebhooks');
        $this->assertBelongs($app, $webhook);

        $webhook = $this->subscriptions->update($webhook, $request->validated());

        return $this->resourceResponse(new WebhookSubscriptionResource($webhook));
    }

    /** POST /api/apps/{app}/webhooks/{webhook}/enable */
    public function enable(Request $request, App $app, WebhookSubscription $webhook): JsonResponse
    {
        $this->authorizeDashboard($request, $app, 'manageWebhooks');
        $this->assertBelongs($app, $webhook);

        $webhook = $this->subscriptions->enable($webhook);

        return $this->resourceResponse(new WebhookSubscriptionResource($webhook));
    }

    /** POST /api/apps/{app}/webhooks/{webhook}/disable */
    public function disable(Request $request, App $app, WebhookSubscription $webhook): JsonResponse
    {
        $this->authorizeDashboard($request, $app, 'manageWebhooks');
        $this->assertBelongs($app, $webhook);

        $webhook = $this->subscriptions->disable($webhook);

        return $this->resourceResponse(new WebhookSubscriptionResource($webhook));
    }

    /** POST /api/apps/{app}/webhooks/{webhook}/rotate-secret — returns the one-time signing secret. */
    public function rotateSecret(Request $request, App $app, WebhookSubscription $webhook): JsonResponse
    {
        $this->authorizeDashboard($request, $app, 'manageWebhooks');
        $this->assertBelongs($app, $webhook);

        $result = $this->subscriptions->rotateSecret($webhook);

        return $this->successResponse([
            // Revealed exactly once, at rotation. Never returned by any read endpoint.
            'signing_secret' => $result['signing_secret'],
            'secret_version' => (int) $result['subscription']->secret_version,
        ]);
    }

    /** DELETE /api/apps/{app}/webhooks/{webhook} — soft delete. */
    public function destroy(Request $request, App $app, WebhookSubscription $webhook): JsonResponse
    {
        $this->authorizeDashboard($request, $app, 'manageWebhooks');
        $this->assertBelongs($app, $webhook);

        $this->subscriptions->delete($webhook);

        return $this->deletedResponse('Webhook subscription deleted.');
    }

    /** GET /api/apps/{app}/webhooks/{webhook}/deliveries */
    public function deliveries(Request $request, App $app, WebhookSubscription $webhook): JsonResponse
    {
        $this->authorizeDashboard($request, $app, 'viewWebhooks');
        $this->assertBelongs($app, $webhook);

        [$limit, $skip] = $this->pagination($request);

        $query = WebhookDelivery::query()
            ->where('app_id', $app->id)
            ->where('subscription_id', $webhook->id)
            ->latest('id');
        $total = (clone $query)->count();

        $items = $query->skip($skip)->take($limit)->get();

        return $this->paginatedResponse(
            WebhookDeliveryResource::collection($items),
            $total,
            $limit,
            $skip,
        );
    }

    /** GET /api/apps/{app}/webhooks/{webhook}/deliveries/{delivery} */
    public function showDelivery(
        Request $request,
        App $app,
        WebhookSubscription $webhook,
        WebhookDelivery $delivery,
    ): JsonResponse {
        $this->authorizeDashboard($request, $app, 'viewWebhooks');
        $this->assertBelongs($app, $webhook);
        $this->assertDeliveryBelongs($app, $webhook, $delivery);

        return $this->resourceResponse(new WebhookDeliveryResource($delivery));
    }

    /** POST /api/apps/{app}/webhooks/{webhook}/deliveries/{delivery}/retry */
    public function retryDelivery(
        Request $request,
        App $app,
        WebhookSubscription $webhook,
        WebhookDelivery $delivery,
    ): JsonResponse {
        $this->authorizeDashboard($request, $app, 'manageWebhooks');
        $this->assertBelongs($app, $webhook);
        $this->assertDeliveryBelongs($app, $webhook, $delivery);

        if (! $this->subscriptions->isRetryable($delivery)) {
            return $this->errorResponse(
                'Only a failed delivery can be retried; a delivered or in-flight delivery cannot.',
                status: 409,
            );
        }

        $delivery = $this->subscriptions->retryDelivery($delivery);

        return $this->resourceResponse(new WebhookDeliveryResource($delivery));
    }

    /** POST /api/apps/{app}/webhooks/{webhook}/test — synthetic, SSRF-checked, signed delivery. */
    public function test(Request $request, App $app, WebhookSubscription $webhook): JsonResponse
    {
        $this->authorizeDashboard($request, $app, 'manageWebhooks');
        $this->assertBelongs($app, $webhook);

        $delivery = $this->subscriptions->testDelivery($app, $webhook);

        return $this->successResponse([
            'delivery' => $delivery->safeFields(),
        ], status: 202);
    }

    /**
     * Gate a dashboard (session) principal with the App policy. Key principals are already gated by
     * the capability registry in the auth middleware, and public/app-user principals never reach
     * these routes. Reads the principal from the request attribute (not AppContext, which is null on
     * these routes) so a dashboard member without the permission cannot slip through.
     */
    private function authorizeDashboard(Request $request, App $app, string $ability): void
    {
        $principal = $this->principal($request);
        if ($principal instanceof PrincipalDTO && $principal->isDashboardUser()) {
            $this->authorize($ability, $app);
        }
    }

    private function principal(Request $request): ?PrincipalDTO
    {
        $principal = $request->attributes->get('principal');

        return $principal instanceof PrincipalDTO ? $principal : null;
    }

    private function assertBelongs(App $app, WebhookSubscription $webhook): void
    {
        abort_if((int) $webhook->app_id !== (int) $app->id, 404);
    }

    private function assertDeliveryBelongs(App $app, WebhookSubscription $webhook, WebhookDelivery $delivery): void
    {
        abort_if((int) $delivery->app_id !== (int) $app->id, 404);
        abort_if((int) $delivery->subscription_id !== (int) $webhook->id, 404);
    }

    /**
     * Parse-style limit/skip bounds shared by the list endpoints.
     *
     * @return array{0:int,1:int}
     */
    private function pagination(Request $request): array
    {
        $limit = min(100, max(1, (int) $request->query('limit', 25)));
        $skip = max(0, (int) $request->query('skip', 0));

        return [$limit, $skip];
    }
}
