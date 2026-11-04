<?php

namespace Modules\Collections\app\Http\Controllers;

use App\Http\Traits\ApiResponse;
use App\Support\PrincipalDTO;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Collections\app\Services\CollectionService;
use Modules\Records\app\Services\RecordAuthorizationService;

class CollectionMigrationController extends Controller
{
    use ApiResponse;
    use AuthorizesRequests;

    public function __construct(
        protected CollectionService $collectionService,
        protected RecordAuthorizationService $recordAuthorization,
    ) {}

    /**
     * List schema migration history for a collection.
     *
     * GET /api/apps/{app}/collections/{collection}/migrations
     */
    public function index(App $app, Collection $collection): JsonResponse
    {
        $this->authorize('view', $app);

        if ($collection->app_id !== $app->id) {
            abort(404);
        }

        // Schema history is schema: field names and types for every version. This route
        // takes `collections.read`, which every public key type holds, so without the
        // same gate the other collection routes apply, a client key could read the shape
        // of a server-only `prices` table that `show` answers 404 for.
        $principal = request()->attributes->get('principal');

        if ($principal instanceof PrincipalDTO && $principal->isPublicKey()) {
            abort_unless(
                $this->recordAuthorization->keyMayReadCollection($principal, $app, $collection),
                404,
            );
        }

        $history = $this->collectionService->schemaMigrationHistory($collection);

        return $this->successResponse($history->map(fn ($m) => [
            'id' => $m->id,
            'version' => $m->version,
            'schema_before' => $m->schema_before,
            'schema_after' => $m->schema_after,
            'description' => $m->description,
            'created_at' => $m->created_at?->toISOString(),
        ])->values()->all());
    }

    /**
     * Rollback the collection schema to the previous migration.
     *
     * POST /api/apps/{app}/collections/{collection}/migrations/rollback
     */
    public function rollback(App $app, Collection $collection): JsonResponse
    {
        $this->authorize('update', $app);

        if ($collection->app_id !== $app->id) {
            abort(404);
        }

        try {
            $collection = $this->collectionService->rollbackSchema($collection);
        } catch (\RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), [], 422);
        }

        return $this->resourceResponse(new \Modules\Collections\app\Transformers\CollectionResource($collection));
    }
}
