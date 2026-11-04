<?php

namespace Modules\Collections\app\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Routing\Controller;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Transformers\AppResource;
use Modules\Collections\app\Models\Collection;
use Modules\Collections\app\Services\CollectionService;
use Modules\Collections\app\Transformers\CollectionResource;

class CollectionPageController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        protected CollectionService $collectionService,
    ) {}

    /**
     * Display collections for an app (Inertia page).
     */
    public function index(App $app): InertiaResponse
    {
        $this->authorize('view', $app);

        $result = $this->collectionService->listForApp($app, limit: 100);

        return Inertia::render('apps/collections/index', [
            'app' => new AppResource($app),
            'collections' => CollectionResource::collection($result['items']),
            'relationTargetCollections' => $result['items']
                ->pluck('name')
                ->push('app_users')
                ->unique()
                ->sort()
                ->values(),
        ]);
    }

    /**
     * Display a single collection (Inertia page).
     */
    public function show(App $app, Collection $collection): InertiaResponse
    {
        $this->authorize('view', $app);

        $collection->loadCount('records');
        $result = $this->collectionService->listForApp($app, limit: 100);

        return Inertia::render('apps/collections/show', [
            'app' => new AppResource($app),
            'collection' => new CollectionResource($collection),
            'relationTargetCollections' => $result['items']
                ->pluck('name')
                ->push('app_users')
                ->unique()
                ->sort()
                ->values(),
        ]);
    }
}
