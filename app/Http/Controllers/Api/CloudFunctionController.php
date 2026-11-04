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
     */
    public function store(Request $request, App $app): JsonResponse
    {
        Gate::authorize('manageCloudCode', $app);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'code' => 'required|string',
            'runtime' => 'nullable|string|in:php',
            'timeout' => 'nullable|integer|min:1|max:300',
            'memory_limit' => 'nullable|integer|min:32|max:512',
        ]);

        $existing = CloudFunction::query()
            ->where('app_id', $app->id)
            ->where('name', $validated['name'])
            ->first();

        if ($existing) {
            return $this->errorResponse("Function '{$validated['name']}' already exists.", status: 409);
        }

        $function = CloudFunction::query()->create([
            'app_id' => $app->id,
            'name' => $validated['name'],
            'code' => $validated['code'],
            'runtime' => $validated['runtime'] ?? 'php',
            'timeout' => $validated['timeout'] ?? 30,
            'memory_limit' => $validated['memory_limit'] ?? 128,
        ]);

        return $this->createdResponse(new \Illuminate\Http\Resources\Json\JsonResource($function));
    }

    /**
     * PUT /api/apps/{app}/functions/{name}
     */
    public function update(Request $request, App $app, string $name): JsonResponse
    {
        Gate::authorize('manageCloudCode', $app);

        $validated = $request->validate([
            'code' => 'required|string',
            'runtime' => 'nullable|string|in:php',
            'timeout' => 'nullable|integer|min:1|max:300',
            'memory_limit' => 'nullable|integer|min:32|max:512',
            'active' => 'nullable|boolean',
        ]);

        $function = CloudFunction::query()
            ->where('app_id', $app->id)
            ->where('name', $name)
            ->first();

        if (! $function) {
            return $this->notFoundResponse("Function '{$name}' not found.");
        }

        $function->update([
            'code' => $validated['code'],
            'runtime' => $validated['runtime'] ?? $function->runtime,
            'timeout' => $validated['timeout'] ?? $function->timeout,
            'memory_limit' => $validated['memory_limit'] ?? $function->memory_limit,
            'active' => $validated['active'] ?? $function->active,
        ]);

        return $this->successResponse($function->fresh());
    }

    /**
     * POST /api/apps/{app}/hooks
     */
    public function storeHook(Request $request, App $app): JsonResponse
    {
        Gate::authorize('manageCloudCode', $app);

        $validated = $request->validate([
            'collection_id' => 'required|integer|exists:collections,id',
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

        $hook = CloudHook::query()->create([
            'app_id' => $app->id,
            'collection_id' => $validated['collection_id'],
            'event_type' => $validated['event_type'],
            'function_name' => $validated['function_name'],
        ]);

        return $this->createdResponse(new \Illuminate\Http\Resources\Json\JsonResource($hook));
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
