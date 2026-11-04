<?php

namespace Modules\Collections\app\Http\Controllers;

use App\Http\Traits\ApiResponse;
use App\Support\PrincipalDTO;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Http\Requests\StoreCollectionRequest;
use Modules\Collections\app\Http\Requests\UpdateCollectionRequest;
use Modules\Collections\app\Models\Collection;
use Modules\Collections\app\Services\CollectionService;
use Modules\Collections\app\Transformers\CollectionResource;
use Modules\Records\app\Services\RecordAuthorizationService;

class CollectionController extends Controller
{
    use ApiResponse;
    use AuthorizesRequests;

    public function __construct(
        protected CollectionService $collectionService,
        protected RecordAuthorizationService $recordAuthorization,
    ) {}

    /**
     * List all collections for an app.
     *
     * GET /api/apps/{app}/collections
     * Query: ?limit=20&skip=0 (offset supported for backward compat)
     */
    public function index(Request $request, App $app): JsonResponse
    {
        $this->authorize('view', $app);

        $limit = (int) $request->query('limit', 20);
        $skip = (int) ($request->query('skip') ?? $request->query('offset', 0));

        $result = $this->listVisibleToCaller($request, $app, $limit, $skip);

        return $this->paginatedResponse(
            CollectionResource::collection($result['items']),
            $result['total'],
            $limit,
            $skip,
        );
    }

    /**
     * Create a new collection.
     *
     * POST /api/apps/{app}/collections
     */
    public function store(StoreCollectionRequest $request, App $app): JsonResponse
    {
        $this->authorize('update', $app);

        $collection = $this->collectionService->create($app, $request->validated());

        return $this->createdResponse(new CollectionResource($collection));
    }

    /**
     * Show a single collection.
     *
     * GET /api/apps/{app}/collections/{collection}
     */
    public function show(App $app, Collection $collection): JsonResponse
    {
        $this->authorize('view', $app);

        $this->assertCollectionVisibleToCaller(request(), $app, $collection);

        $collection->loadCount('records');

        return $this->resourceResponse(new CollectionResource($collection));
    }

    /**
     * A public key type reaches these routes -- it holds `collections.read` -- so without
     * this it would read back the name, schema and record count of every collection in
     * the app, including the server-only ones it cannot read a single record from. The
     * schema of a `prices` or `entitlements` table is itself worth hiding.
     *
     * Filtering happens before the page is sliced, not after. Slicing first and then
     * removing rows leaves gaps where the hidden collections sat, so walking `skip` with
     * `limit=1` would count them and locate them exactly -- the fact this is meant to
     * hide -- and it hands every caller ragged pages and a `total` that changes per page.
     *
     * @return array{items: \Illuminate\Support\Collection<int, Collection>, total: int}
     */
    protected function listVisibleToCaller(Request $request, App $app, int $limit, int $skip): array
    {
        $principal = $request->attributes->get('principal');

        if (! $principal instanceof PrincipalDTO || ! $principal->isPublicKey()) {
            return $this->collectionService->listForApp($app, $limit, $skip);
        }

        $visible = $this->collectionService->allForApp($app)->filter(
            fn (Collection $collection): bool => $this->recordAuthorization
                ->keyMayReadCollection($principal, $app, $collection),
        )->values();

        return [
            'items' => $visible->slice($skip, $limit)->values(),
            'total' => $visible->count(),
        ];
    }

    protected function assertCollectionVisibleToCaller(Request $request, App $app, Collection $collection): void
    {
        $principal = $request->attributes->get('principal');

        if (! $principal instanceof PrincipalDTO || ! $principal->isPublicKey()) {
            return;
        }

        abort_unless(
            $this->recordAuthorization->keyMayReadCollection($principal, $app, $collection),
            404,
        );
    }

    /**
     * Update a collection.
     *
     * PUT /api/apps/{app}/collections/{collection}
     */
    public function update(UpdateCollectionRequest $request, App $app, Collection $collection): JsonResponse
    {
        $this->authorize('update', $app);

        $collection = $this->collectionService->update($collection, $request->validated());

        return $this->resourceResponse(new CollectionResource($collection));
    }

    /**
     * Delete a collection.
     *
     * DELETE /api/apps/{app}/collections/{collection}
     */
    public function destroy(App $app, Collection $collection): JsonResponse
    {
        $this->authorize('update', $app);

        $this->collectionService->delete($collection);

        return $this->deletedResponse('Collection deleted successfully.');
    }
}
