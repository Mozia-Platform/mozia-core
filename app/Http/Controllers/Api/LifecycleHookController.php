<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\StoreLifecycleHookRequest;
use App\Http\Requests\UpdateLifecycleHookRequest;
use App\Http\Traits\ApiResponse;
use App\Models\LifecycleHook;
use App\Models\LifecycleHookExecution;
use App\Services\LifecycleHooks\LifecycleHookService;
use App\Support\PrincipalDTO;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Apps\app\Models\App;

/**
 * Privileged lifecycle hook management API (Core 1.5.0). Hook CRUD, activate/deactivate, secret
 * rotation, execution history and a synthetic signed test request. Additive to the 1.4.0 Webhooks
 * management API and modelled on it exactly.
 *
 * Authorization is layered. Key principals are gated by the lifecycle_hooks.read /
 * lifecycle_hooks.manage capabilities in the auth middleware (capability registry) before a method
 * runs — a public/client key holds neither capability, so it never reaches here. Dashboard (session)
 * principals pass that middleware on app membership alone, so each method re-gates them with the App
 * policy, reading the principal from the request attribute the auth middleware set.
 *
 * These routes do not run ResolveAppContext, so AppContext::fromRequest() would be null here; the
 * past push authz gap was exactly this — a dashboard member with no permission slipping through
 * because the gate keyed off a null AppContext. Reading the PrincipalDTO from the request attribute
 * closes it. Every query is scoped to the route {app}, and a cross-app hook id is treated as not found.
 */
class LifecycleHookController extends Controller
{
    use ApiResponse;
    use AuthorizesRequests;

    public function __construct(
        private readonly LifecycleHookService $hooks,
    ) {}

    /** GET /api/apps/{app}/lifecycle-hooks */
    public function index(Request $request, App $app): JsonResponse
    {
        $this->authorizeDashboard($request, $app, 'viewLifecycleHooks');

        [$limit, $skip] = $this->pagination($request);

        $query = LifecycleHook::query()->where('app_id', $app->id)->latest('id');
        $total = (clone $query)->count();

        $items = $query->skip($skip)->take($limit)->get()
            ->map(fn (LifecycleHook $hook): array => $hook->safeMetadata())->all();

        return response()->json([
            'success' => true,
            'data' => $items,
            'meta' => [
                'limit' => $limit,
                'skip' => $skip,
                'total' => $total,
            ],
        ]);
    }

    /** POST /api/apps/{app}/lifecycle-hooks — returns the one-time signing secret. */
    public function store(StoreLifecycleHookRequest $request, App $app): JsonResponse
    {
        $this->authorizeDashboard($request, $app, 'manageLifecycleHooks');

        $result = $this->hooks->create($app, $request->validated(), $this->principal($request));

        return $this->successResponse([
            'hook' => $result['hook']->safeMetadata(),
            // Revealed exactly once, at creation. It is never returned by any read endpoint.
            'secret' => $result['secret'],
        ], status: 201);
    }

    /** GET /api/apps/{app}/lifecycle-hooks/{lifecycleHook} */
    public function show(Request $request, App $app, LifecycleHook $lifecycleHook): JsonResponse
    {
        $this->authorizeDashboard($request, $app, 'viewLifecycleHooks');
        $this->assertBelongs($app, $lifecycleHook);

        return $this->successResponse($lifecycleHook->safeMetadata());
    }

    /** PATCH /api/apps/{app}/lifecycle-hooks/{lifecycleHook} */
    public function update(UpdateLifecycleHookRequest $request, App $app, LifecycleHook $lifecycleHook): JsonResponse
    {
        $this->authorizeDashboard($request, $app, 'manageLifecycleHooks');
        $this->assertBelongs($app, $lifecycleHook);

        $lifecycleHook = $this->hooks->update($lifecycleHook, $request->validated());

        return $this->successResponse($lifecycleHook->safeMetadata());
    }

    /** POST /api/apps/{app}/lifecycle-hooks/{lifecycleHook}/activate */
    public function activate(Request $request, App $app, LifecycleHook $lifecycleHook): JsonResponse
    {
        $this->authorizeDashboard($request, $app, 'manageLifecycleHooks');
        $this->assertBelongs($app, $lifecycleHook);

        $lifecycleHook = $this->hooks->activate($lifecycleHook);

        return $this->successResponse($lifecycleHook->safeMetadata());
    }

    /** POST /api/apps/{app}/lifecycle-hooks/{lifecycleHook}/deactivate */
    public function deactivate(Request $request, App $app, LifecycleHook $lifecycleHook): JsonResponse
    {
        $this->authorizeDashboard($request, $app, 'manageLifecycleHooks');
        $this->assertBelongs($app, $lifecycleHook);

        $lifecycleHook = $this->hooks->deactivate($lifecycleHook);

        return $this->successResponse($lifecycleHook->safeMetadata());
    }

    /** POST /api/apps/{app}/lifecycle-hooks/{lifecycleHook}/rotate-secret — returns the one-time secret. */
    public function rotateSecret(Request $request, App $app, LifecycleHook $lifecycleHook): JsonResponse
    {
        $this->authorizeDashboard($request, $app, 'manageLifecycleHooks');
        $this->assertBelongs($app, $lifecycleHook);

        $result = $this->hooks->rotateSecret($lifecycleHook);

        return $this->successResponse([
            // Revealed exactly once, at rotation. Never returned by any read endpoint.
            'secret' => $result['secret'],
            'secret_version' => (int) $result['hook']->secret_version,
        ]);
    }

    /** DELETE /api/apps/{app}/lifecycle-hooks/{lifecycleHook} */
    public function destroy(Request $request, App $app, LifecycleHook $lifecycleHook): JsonResponse
    {
        $this->authorizeDashboard($request, $app, 'manageLifecycleHooks');
        $this->assertBelongs($app, $lifecycleHook);

        $this->hooks->delete($lifecycleHook);

        return $this->deletedResponse('Lifecycle hook deleted.');
    }

    /** GET /api/apps/{app}/lifecycle-hooks/{lifecycleHook}/executions */
    public function executions(Request $request, App $app, LifecycleHook $lifecycleHook): JsonResponse
    {
        $this->authorizeDashboard($request, $app, 'viewLifecycleHooks');
        $this->assertBelongs($app, $lifecycleHook);

        [$limit, $skip] = $this->pagination($request);

        $query = LifecycleHookExecution::query()
            ->where('app_id', $app->id)
            ->where('hook_id', $lifecycleHook->id)
            ->latest('id');
        $total = (clone $query)->count();

        $items = $query->skip($skip)->take($limit)->get()->map(
            fn (LifecycleHookExecution $e): array => $this->executionProjection($e),
        )->all();

        return response()->json([
            'success' => true,
            'data' => $items,
            'meta' => array_filter([
                'limit' => $limit,
                'skip' => $skip,
                'total' => $total,
            ], static fn ($v): bool => $v !== null),
        ]);
    }

    /** POST /api/apps/{app}/lifecycle-hooks/{lifecycleHook}/test — synthetic, SSRF-checked, signed request. */
    public function test(Request $request, App $app, LifecycleHook $lifecycleHook): JsonResponse
    {
        $this->authorizeDashboard($request, $app, 'manageLifecycleHooks');
        $this->assertBelongs($app, $lifecycleHook);

        $outcome = $this->hooks->test($app, $lifecycleHook);

        return $this->successResponse(['result' => $outcome], status: 202);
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

    private function assertBelongs(App $app, LifecycleHook $hook): void
    {
        abort_if((int) $hook->app_id !== (int) $app->id, 404);
    }

    /** @return array<string, mixed> */
    private function executionProjection(LifecycleHookExecution $execution): array
    {
        return [
            'id' => $execution->id,
            'hook_id' => $execution->hook_id,
            'event' => $execution->event,
            'phase' => $execution->phase,
            'url' => $execution->url,
            'record_id' => $execution->record_id,
            'outcome' => $execution->outcome,
            'status_code' => $execution->status_code,
            'duration_ms' => $execution->duration_ms,
            'attempt' => $execution->attempt,
            'error_reason' => $execution->error_reason,
            'correlation_id' => $execution->correlation_id,
            'created_at' => optional($execution->created_at)->toISOString(),
        ];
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
