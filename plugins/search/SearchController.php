<?php

namespace Plugins\Search;

use App\Http\Traits\ApiResponse;
use App\Support\PrincipalDTO;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Apps\app\Models\App;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Transformers\RecordResource;

class SearchController extends Controller
{
    use ApiResponse, AuthorizesRequests;

    public function __construct(
        protected SearchService $searchService,
    ) {}

    /**
     * GET /api/apps/{app}/search?q=term&limit=20&skip=0&collection_id=1
     */
    public function search(Request $request, App $app): JsonResponse
    {
        $request->validate([
            'q' => ['required', 'string', 'min:1', 'max:200'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'skip' => ['sometimes', 'integer', 'min:0'],
            // No `exists` rule, deliberately. Validating existence here made the id an
            // oracle: a missing id answered 422 while a real-but-hidden one answered 200
            // with an empty page, which distinguishes exactly what the collection gate
            // exists to hide. An unknown id now falls through to the same empty result a
            // hidden one produces, and tenancy is enforced by the query's app scope.
            'collection_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        $principal = $request->attributes->get('principal');

        // Search read no capability at all: `mozia.app-auth` admits a dashboard session on
        // membership, and a dashboard principal is exempt from the collection gate
        // (`readableCollectionIds()` returns null = every collection), so a role holding
        // no permissions searched the whole app. App users are gated per collection as
        // before; a key resolves through Gate::before to the route capability.
        if (! ($principal instanceof PrincipalDTO && $principal->isAppUser())) {
            $this->authorize('viewAny', [Record::class, $app]);
        }

        $result = $this->searchService->search(
            app: $app,
            term: $request->query('q'),
            limit: (int) $request->query('limit', 20),
            skip: (int) $request->query('skip', 0),
            collectionId: $request->query('collection_id') ? (int) $request->query('collection_id') : null,
            principal: $principal instanceof PrincipalDTO ? $principal : null,
        );

        return $this->paginatedResponse(
            RecordResource::collection($result['items']),
            $result['total'],
            (int) $request->query('limit', 20),
            (int) $request->query('skip', 0),
        );
    }
}
