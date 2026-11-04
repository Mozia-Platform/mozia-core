<?php

namespace Modules\Apps\app\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Services\AppService;
use Modules\Apps\app\Transformers\AppResource;

class AppPageController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        protected AppService $appService,
    ) {}

    /**
     * Display the app creation wizard (Inertia page).
     */
    public function create(): InertiaResponse
    {
        return Inertia::render('apps/create', [
            'templates' => [
                ['id' => 'blank', 'name' => 'Blank', 'description' => 'Start from scratch', 'collections' => []],
                ['id' => 'blog', 'name' => 'Blog', 'description' => 'Posts and comments', 'collections' => ['posts', 'comments']],
                ['id' => 'chat', 'name' => 'Chat', 'description' => 'Rooms and messages', 'collections' => ['rooms', 'messages', 'members']],
                ['id' => 'ecommerce', 'name' => 'E-commerce', 'description' => 'Products and orders', 'collections' => ['products', 'orders', 'order_items']],
                ['id' => 'social', 'name' => 'Social Network', 'description' => 'Profiles, posts, comments, likes, follows', 'collections' => ['profiles', 'posts', 'comments', 'likes', 'follows']],
            ],
        ]);
    }

    /**
     * Display the list of apps (Inertia page).
     */
    public function index(Request $request): InertiaResponse
    {
        $result = $this->appService->listForUser($request->user(), limit: 100);

        return Inertia::render('apps/index', [
            'apps' => AppResource::collection($result['items']),
        ]);
    }

    /**
     * Display a single app detail (Inertia page).
     */
    public function show(Request $request, App $app): InertiaResponse
    {
        $this->authorize('view', $app);

        $app->loadCount(['collections', 'users', 'records', 'files']);
        $app->load('owner');

        return Inertia::render('apps/show', [
            'app' => new AppResource($app),
        ]);
    }
}
