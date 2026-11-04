<?php

namespace Modules\Files\app\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Routing\Controller;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Transformers\AppResource;
use Modules\Files\app\Services\FileService;
use Modules\Files\app\Transformers\FileResource;

class FilePageController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        protected FileService $fileService,
    ) {}

    /**
     * Display files for an app (Inertia page).
     */
    public function index(App $app): InertiaResponse
    {
        $this->authorize('readFiles', $app);

        $result = $this->fileService->listForApp($app, limit: 100);

        return Inertia::render('apps/files/index', [
            'app' => new AppResource($app),
            'files' => FileResource::collection($result['items']),
        ]);
    }
}
