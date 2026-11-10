<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\CloudCode\CloudCodeDisabledException;
use App\Http\Traits\ApiResponse;
use App\Models\CloudFunction;
use App\Models\CloudHook;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Apps\app\Models\App;

class CloudFunctionController extends Controller
{
    use ApiResponse;

    /**
     * POST /api/apps/{app}/functions/{name}
     */
    public function invoke(Request $request, App $app, string $name): JsonResponse
    {
        Gate::authorize('manageCloudCode', $app);

        return $this->errorResponse(
            CloudCodeDisabledException::MESSAGE,
            status: 503,
            code: CloudCodeDisabledException::ERROR_CODE,
        );
    }

    /**
     * GET /api/apps/{app}/functions
     */
    public function index(App $app): JsonResponse
    {
        Gate::authorize('manageCloudCode', $app);

        $functions = CloudFunction::query()
            ->where('app_id', $app->id)
            ->select(['id', 'name', 'runtime', 'active', 'timeout', 'memory_limit', 'created_at'])
            ->get();

        return $this->successResponse($functions);
    }

    /**
     * POST /api/apps/{app}/functions
     *
     * REL-06: 503 CLOUD_CODE_DISABLED. Nothing can run a function, so storing one would
     * only look like it worked.
     */
    public function store(Request $request, App $app): JsonResponse
    {
        Gate::authorize('manageCloudCode', $app);

        throw new CloudCodeDisabledException;
    }

    /**
     * PUT /api/apps/{app}/functions/{name}
     *
     * REL-06: 503 CLOUD_CODE_DISABLED for an existing function, 404 for an unknown one.
     * Stored functions are kept as they are.
     */
    public function update(Request $request, App $app, string $name): JsonResponse
    {
        Gate::authorize('manageCloudCode', $app);

        $exists = CloudFunction::query()
            ->where('app_id', $app->id)
            ->where('name', $name)
            ->exists();

        if (! $exists) {
            return $this->notFoundResponse("Function '{$name}' not found.");
        }

        throw new CloudCodeDisabledException;
    }

    /**
     * POST /api/apps/{app}/hooks
     *
     * REL-06: a valid request answers 503 CLOUD_CODE_DISABLED and creates nothing: an
     * active hook could not run, it would only block writes to its collection.
     *
     * The request is still validated first, against THIS app: `exists:collections,id`
     * used to accept any app's collection, so a hook could be created against a
     * collection the caller does not own.
     */
    public function storeHook(Request $request, App $app): JsonResponse
    {
        Gate::authorize('manageCloudCode', $app);

        $validated = $request->validate([
            'collection_id' => ['required', 'integer', Rule::exists('collections', 'id')->where('app_id', $app->id)],
            'event_type' => 'required|string|in:'.implode(',', CloudHook::VALID_EVENTS),
            'function_name' => 'required|string|max:255',
        ]);

        $function = CloudFunction::query()
            ->where('app_id', $app->id)
            ->where('name', $validated['function_name'])
            ->first();

        if (! $function) {
            return $this->notFoundResponse("Function '{$validated['function_name']}' not found.");
        }

        throw new CloudCodeDisabledException;
    }

    /**
     * GET /api/apps/{app}/hooks
     */
    public function indexHooks(App $app): JsonResponse
    {
        Gate::authorize('manageCloudCode', $app);

        $hooks = CloudHook::query()
            ->where('app_id', $app->id)
            ->get();

        return $this->successResponse($hooks);
    }

    /**
     * PUT /api/apps/{app}/hooks/{hook}
     *
     * REL-06: deactivating (`active: false`) is always allowed; activating is refused.
     */
    public function updateHook(Request $request, App $app, CloudHook $hook): JsonResponse
    {
        Gate::authorize('manageCloudCode', $app);

        if ($hook->app_id !== $app->id) {
            return $this->notFoundResponse('Hook not found.');
        }

        $validated = $request->validate([
            'collection_id' => 'sometimes|required|integer|exists:collections,id',
            'event_type' => 'sometimes|required|string|in:'.implode(',', CloudHook::VALID_EVENTS),
            'function_name' => 'sometimes|required|string|max:255',
            'active' => 'nullable|boolean',
        ]);

        if (isset($validated['collection_id'])) {
            $collectionBelongsToApp = \Modules\Collections\app\Models\Collection::query()
                ->where('id', $validated['collection_id'])
                ->where('app_id', $app->id)
                ->exists();
            if (! $collectionBelongsToApp) {
                return $this->errorResponse('Collection does not belong to this app.', status: 422);
            }
        }

        if (isset($validated['function_name'])) {
            $function = CloudFunction::query()
                ->where('app_id', $app->id)
                ->where('name', $validated['function_name'])
                ->first();

            if (! $function) {
                return $this->notFoundResponse("Function '{$validated['function_name']}' not found.");
            }
        }

        // REL-06: a hook may be switched off or edited while it stays off, never switched on
        // or re-pointed while on. Either would put an active hook on a collection whose
        // writes it could only block.
        $staysActive = (bool) ($validated['active'] ?? $hook->active);
        $repointed = collect(['collection_id', 'event_type', 'function_name'])
            ->contains(fn (string $key): bool => array_key_exists($key, $validated) && $validated[$key] != $hook->{$key});

        if ($staysActive && (! $hook->active || $repointed)) {
            throw new CloudCodeDisabledException;
        }

        $hook->update($validated);

        return $this->successResponse($hook->fresh());
    }

    /**
     * DELETE /api/apps/{app}/hooks/{hook}
     */
    public function destroyHook(App $app, CloudHook $hook): JsonResponse
    {
        Gate::authorize('manageCloudCode', $app);

        if ($hook->app_id !== $app->id) {
            return $this->notFoundResponse('Hook not found.');
        }

        $hook->delete();

        return $this->deletedResponse('Hook deleted successfully.');
    }
}
