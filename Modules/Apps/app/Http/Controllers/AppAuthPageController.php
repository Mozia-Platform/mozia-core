<?php

namespace Modules\Apps\app\Http\Controllers;

use Illuminate\Routing\Controller;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Modules\Apps\app\Models\App;

class AppAuthPageController extends Controller
{
    /**
     * Display the per-app login page.
     */
    public function login(App $app): InertiaResponse
    {
        return Inertia::render('apps/auth/login', [
            'app' => [
                'id' => $app->id,
                'name' => $app->name,
                'slug' => $app->slug,
                'description' => $app->description,
            ],
        ]);
    }

    /**
     * Display the per-app signup page.
     */
    public function signup(App $app): InertiaResponse
    {
        return Inertia::render('apps/auth/signup', [
            'app' => [
                'id' => $app->id,
                'name' => $app->name,
                'slug' => $app->slug,
                'description' => $app->description,
            ],
        ]);
    }
}
