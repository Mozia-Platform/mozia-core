<?php

namespace App\Http\Controllers\Api;

use App\Http\Traits\ApiResponse;
use App\Models\FunctionInvocation;
use App\Models\FunctionRevision;
use App\Models\MoziaFunction;
use App\Services\Functions\FunctionException;
use App\Services\Functions\FunctionInvocationDispatcher;
use App\Services\Functions\FunctionService;
use App\Support\PrincipalDTO;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Apps\app\Models\App;

/**
 * Privileged OSS Functions Runtime management + invocation API (Core 1.6.0). SEPARATE subsystem from
 * the disabled in-process CloudCode (untouched). Functions execute OUT-OF-PROCESS in an isolated
 * sandbox; this controller never runs code — it drives the control-plane services.
 *
 * Authorization is layered exactly like the lifecycle hooks controller. Key principals are gated by the
 * functions.read / functions.manage / functions.invoke capabilities in the auth middleware before a
 * method runs. Dashboard (session) principals pass that middleware on app membership alone, so each
 * method re-gates them with the App policy, reading the PrincipalDTO from the request attribute (these
 * routes do not run ResolveAppContext, so a null-AppContext gate would be the push bug — avoided).
 * Every query is scoped to the route {app}; a cross-app id is treated as not found.
 */
class FunctionController extends Controller
{
    use ApiResponse;
    use AuthorizesRequests;

    public function __construct(
        private readonly FunctionService $service,
        private readonly FunctionInvocationDispatcher $dispatcher,
    ) {}

    /** GET /api/apps/{app}/functions */
    public function index(Request $request, App $app): JsonResponse
    {
        $this->authorizeDashboard($request, $app, 'viewFunctions');
        [$limit, $skip] = $this->pagination($request);

        $query = MoziaFunction::query()->where('app_id', $app->id)->latest('id');
        $total = (clone $query)->count();
        $items = $query->skip($skip)->take($limit)->get()
            ->map(fn (MoziaFunction $f): array => $f->safeMetadata())->all();

        return response()->json(['success' => true, 'data' => $items, 'meta' => compact('limit', 'skip', 'total')]);
    }

    /** POST /api/apps/{app}/functions */
    public function store(Request $request, App $app): JsonResponse
    {
        $this->authorizeDashboard($request, $app, 'manageFunctions');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:128', 'regex:/^[a-zA-Z][a-zA-Z0-9_-]{0,127}$/'],
            'description' => ['nullable', 'string', 'max:500'],
            'timeout_ms' => ['nullable', 'integer', 'min:100'],
            'memory_mb' => ['nullable', 'integer', 'min:16'],
            'max_concurrency' => ['nullable', 'integer', 'min:1'],
            'invoke_auth' => ['nullable', 'array'],
            'invoke_auth.*' => ['string', 'in:server,dashboard,app_user'],
            'app_user_access' => ['nullable', 'array'],
            'app_user_access.app_user_ids' => ['nullable', 'array'],
            'app_user_access.app_user_ids.*' => ['integer'],
            'execution_identity' => ['nullable', 'string', 'in:caller,service'],
            'service_grants' => ['nullable', 'array'],
            'service_grants.*' => ['string', 'in:records.read,records.write'],
            'allow_net' => ['nullable', 'boolean'],
            'allow_env' => ['nullable', 'array'],
            'env' => ['nullable', 'array'],
        ]);

        try {
            $function = $this->service->create($app, $data, $this->principalMeta($request));
        } catch (FunctionException $e) {
            return $this->fnError($e);
        }

        return response()->json(['success' => true, 'data' => $function->safeMetadata()], 201);
    }

    /** GET /api/apps/{app}/functions/{function} */
    public function show(Request $request, App $app, MoziaFunction $function): JsonResponse
    {
        $this->scope($app, $function);
        $this->authorizeDashboard($request, $app, 'viewFunctions');

        return response()->json(['success' => true, 'data' => $function->safeMetadata()]);
    }

    /** PATCH /api/apps/{app}/functions/{function} */
    public function update(Request $request, App $app, MoziaFunction $function): JsonResponse
    {
        $this->scope($app, $function);
        $this->authorizeDashboard($request, $app, 'manageFunctions');
        $data = $request->validate([
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'timeout_ms' => ['sometimes', 'integer', 'min:100'],
            'memory_mb' => ['sometimes', 'integer', 'min:16'],
            'max_concurrency' => ['sometimes', 'integer', 'min:1'],
            'invoke_auth' => ['sometimes', 'array'],
            'invoke_auth.*' => ['string', 'in:server,dashboard,app_user'],
            'app_user_access' => ['sometimes', 'nullable', 'array'],
            'app_user_access.app_user_ids' => ['nullable', 'array'],
            'app_user_access.app_user_ids.*' => ['integer'],
            'execution_identity' => ['sometimes', 'string', 'in:caller,service'],
            'service_grants' => ['sometimes', 'nullable', 'array'],
            'service_grants.*' => ['string', 'in:records.read,records.write'],
            'allow_net' => ['sometimes', 'boolean'],
            'allow_env' => ['sometimes', 'array'],
            'env' => ['sometimes', 'array'],
        ]);

        return response()->json(['success' => true, 'data' => $this->service->update($function, $data)->safeMetadata()]);
    }

    /** DELETE /api/apps/{app}/functions/{function} */
    public function destroy(Request $request, App $app, MoziaFunction $function): JsonResponse
    {
        $this->scope($app, $function);
        $this->authorizeDashboard($request, $app, 'manageFunctions');
        $this->service->delete($function);

        return response()->json(['success' => true]);
    }

    /** POST /api/apps/{app}/functions/{function}/revisions */
    public function deployRevision(Request $request, App $app, MoziaFunction $function): JsonResponse
    {
        $this->scope($app, $function);
        $this->authorizeDashboard($request, $app, 'manageFunctions');
        $data = $request->validate([
            'source' => ['required', 'string'],
            'entrypoint' => ['nullable', 'string', 'max:128'],
        ]);

        try {
            $revision = $this->service->deployRevision($function, $data['source'], $data['entrypoint'] ?? 'main.js', $this->principalMeta($request));
        } catch (FunctionException $e) {
            return $this->fnError($e);
        }

        return response()->json(['success' => true, 'data' => $revision->safeMetadata()], 201);
    }

    /** GET /api/apps/{app}/functions/{function}/revisions */
    public function revisions(Request $request, App $app, MoziaFunction $function): JsonResponse
    {
        $this->scope($app, $function);
        $this->authorizeDashboard($request, $app, 'viewFunctions');
        [$limit, $skip] = $this->pagination($request);

        $items = FunctionRevision::query()->where('function_id', $function->id)->latest('id')
            ->skip($skip)->take($limit)->get()->map(fn (FunctionRevision $r) => $r->safeMetadata())->all();

        return response()->json(['success' => true, 'data' => $items]);
    }

    /** POST /api/apps/{app}/functions/{function}/activate */
    public function activate(Request $request, App $app, MoziaFunction $function): JsonResponse
    {
        $this->scope($app, $function);
        $this->authorizeDashboard($request, $app, 'manageFunctions');
        $revisionId = (int) $request->input('revision_id', $function->active_revision_id);

        try {
            $function = $this->service->activate($function, $revisionId);
        } catch (FunctionException $e) {
            return $this->fnError($e);
        }

        return response()->json(['success' => true, 'data' => $function->safeMetadata()]);
    }

    /** POST /api/apps/{app}/functions/{function}/deactivate */
    public function deactivate(Request $request, App $app, MoziaFunction $function): JsonResponse
    {
        $this->scope($app, $function);
        $this->authorizeDashboard($request, $app, 'manageFunctions');

        return response()->json(['success' => true, 'data' => $this->service->deactivate($function)->safeMetadata()]);
    }

    /** PUT /api/apps/{app}/functions/{function}/secrets/{name} */
    public function setSecret(Request $request, App $app, MoziaFunction $function, string $name): JsonResponse
    {
        $this->scope($app, $function);
        $this->authorizeDashboard($request, $app, 'manageFunctions');
        $data = $request->validate(['value' => ['required', 'string', 'max:8192']]);

        try {
            $secret = $this->service->setSecret($function, $name, $data['value'], $this->principalMeta($request));
        } catch (FunctionException $e) {
            return $this->fnError($e);
        }

        // Write-only: never echo the value back.
        return response()->json(['success' => true, 'data' => ['name' => $secret->name, 'secret_version' => $secret->secret_version]]);
    }

    /** DELETE /api/apps/{app}/functions/{function}/secrets/{name} */
    public function deleteSecret(Request $request, App $app, MoziaFunction $function, string $name): JsonResponse
    {
        $this->scope($app, $function);
        $this->authorizeDashboard($request, $app, 'manageFunctions');
        $this->service->deleteSecret($function, $name);

        return response()->json(['success' => true]);
    }

    /** POST /api/apps/{app}/functions/{function}/invoke */
    public function invoke(Request $request, App $app, MoziaFunction $function): JsonResponse
    {
        $this->scope($app, $function);
        $principal = $this->principal($request);
        $this->authorizeInvoke($request, $app, $function, $principal);

        if (! config('mozia.functions.available', false)) {
            return response()->json(['success' => false, 'error' => ['code' => 'FUNCTIONS_UNAVAILABLE', 'message' => 'The Functions Runtime is disabled on this deployment.']], 503);
        }
        if (! $function->active || $function->active_revision_id === null) {
            return response()->json(['success' => false, 'error' => ['code' => 'FUNCTION_INACTIVE', 'message' => 'The function is not active.']], 409);
        }

        $data = $request->validate([
            'input' => ['nullable'],
            'mode' => ['nullable', 'string', 'in:sync,async'],
        ]);
        $mode = $data['mode'] ?? 'async';
        $meta = [
            'trigger' => $principal?->isDashboardUser() ? 'dashboard' : 'api',
            'caller_type' => $principal?->type,
            'caller_id' => $this->principalId($principal),
            'depth' => (int) $request->attributes->get('mozia_function_depth', 0),
        ];

        $invocation = $mode === 'sync'
            ? $this->dispatcher->dispatchSync($function, $data['input'] ?? null, $meta)
            : $this->dispatcher->dispatchAsync($function, $data['input'] ?? null, $meta);

        $status = $mode === 'sync' ? 200 : 202;

        // An app-user caller sees the result but NOT diagnostics (logs / raw error) — those are
        // author/operator-only and may carry internal detail about records the function touched.
        $includeDiagnostics = ! ($principal instanceof PrincipalDTO && $principal->isAppUser());

        return response()->json(['success' => true, 'data' => $invocation->safeView($mode === 'sync', $includeDiagnostics)], $status);
    }

    /** GET /api/apps/{app}/functions/{function}/invocations */
    public function invocations(Request $request, App $app, MoziaFunction $function): JsonResponse
    {
        $this->scope($app, $function);
        $this->authorizeDashboard($request, $app, 'viewFunctions');
        [$limit, $skip] = $this->pagination($request);

        $items = FunctionInvocation::query()->where('function_id', $function->id)->latest('id')
            ->skip($skip)->take($limit)->get()->map(fn (FunctionInvocation $i) => $i->safeView(false))->all();

        return response()->json(['success' => true, 'data' => $items]);
    }

    /** GET /api/apps/{app}/functions/{function}/invocations/{invocation} */
    public function invocation(Request $request, App $app, MoziaFunction $function, FunctionInvocation $invocation): JsonResponse
    {
        $this->scope($app, $function);
        if ((int) $invocation->function_id !== (int) $function->id) {
            abort(404);
        }
        $this->authorizeDashboard($request, $app, 'viewFunctions');

        return response()->json(['success' => true, 'data' => $invocation->safeView(true)]);
    }

    // ---- helpers ----

    private function scope(App $app, MoziaFunction $function): void
    {
        if ((int) $function->app_id !== (int) $app->id) {
            abort(404);
        }
    }

    private function authorizeDashboard(Request $request, App $app, string $ability): void
    {
        $principal = $this->principal($request);
        if ($principal instanceof PrincipalDTO && $principal->isDashboardUser()) {
            $this->authorize($ability, $app);
        }
    }

    /** Per-function invocation authorization (contract §5). */
    private function authorizeInvoke(Request $request, App $app, MoziaFunction $function, ?PrincipalDTO $principal): void
    {
        $allowed = $function->invokeAuthSet();

        if ($principal instanceof PrincipalDTO && $principal->isDashboardUser()) {
            // Dashboard caller: needs the functions.invoke permission AND the function to allow dashboard.
            $this->authorize('invokeFunctions', $app);
            if (! in_array('dashboard', $allowed, true)) {
                abort(403, 'This function does not allow dashboard invocation.');
            }

            return;
        }

        if ($principal instanceof PrincipalDTO && $principal->isAppUser()) {
            // App-user caller (Core 1.6.0 M3): the function must opt into `app_user`, the caller must
            // belong to this app (tenant isolation), and pass the per-function allow-list. Capability
            // middleware does not cover app-user sessions, so this is THE gate. Never public.
            if (! $function->appUserCanInvoke($principal, $app)) {
                abort(403, 'This function does not allow app-user invocation.');
            }

            return;
        }

        // Otherwise a server key reached here, meaning it carried the functions.invoke capability
        // (enforced by the auth middleware). Require the function to allow server invocation.
        if (! in_array('server', $allowed, true)) {
            abort(403, 'This function does not allow server-key invocation.');
        }
    }

    private function principal(Request $request): ?PrincipalDTO
    {
        $principal = $request->attributes->get('principal');

        return $principal instanceof PrincipalDTO ? $principal : null;
    }

    private function principalId(?PrincipalDTO $p): ?string
    {
        if ($p === null) {
            return null;
        }

        return match ($p->type) {
            'dashboard_user' => $p->dashboardUserId !== null ? (string) $p->dashboardUserId : null,
            'app_user' => $p->appUserId !== null ? (string) $p->appUserId : null,
            default => $p->appKey?->id !== null ? (string) $p->appKey->id : null,
        };
    }

    /** @return array{type: ?string, id: ?string} */
    private function principalMeta(Request $request): array
    {
        $p = $this->principal($request);

        return ['type' => $p?->type, 'id' => $this->principalId($p)];
    }

    private function fnError(FunctionException $e): JsonResponse
    {
        return response()->json(['success' => false, 'error' => ['code' => $e->errorCode, 'message' => $e->getMessage()]], $e->status);
    }

    /** @return array{0:int,1:int} */
    private function pagination(Request $request): array
    {
        $limit = max(1, min((int) $request->query('limit', 50), 200));
        $skip = max(0, (int) $request->query('skip', 0));

        return [$limit, $skip];
    }
}
