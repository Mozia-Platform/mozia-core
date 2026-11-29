<?php

namespace Modules\Apps\app\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Routing\Controller;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Services\AppKeyService;
use Modules\Apps\app\Services\AppSessionService;
use Modules\Apps\app\Services\InstallationService;
use Modules\Apps\app\Transformers\AppKeyResource;
use Modules\Apps\app\Transformers\AppResource;
use Modules\Apps\app\Transformers\AppSessionResource;
use Modules\Apps\app\Transformers\InstallationResource;

class AppSettingsPageController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        protected AppKeyService $keyService,
        protected AppSessionService $sessionService,
        protected InstallationService $installationService,
    ) {}

    /**
     * Display the app settings page with tabs.
     */
    public function index(App $app): InertiaResponse
    {
        $this->authorize('view', $app);

        $app->loadCount(['collections', 'users', 'records', 'files']);
        $app->load('owner');

        // Each block carries its own gate, because this one page serves three things the
        // API serves under three different capabilities. Authorizing only `view` --
        // membership -- made it the way around all of them: AUTH-04 gates `/push` on
        // `installations.read`, and the same installation rows, with the same app-user
        // names, were one URL away here on membership alone. The page and the API have
        // to answer the same question (DATA-02).
        $user = request()->user();

        $canManageKeys = $user !== null && $user->can('manageKeys', $app);

        $keys = $canManageKeys
            // Revoked keys included so the page can list them under "Revoked and expired".
            ? AppKeyResource::collection($this->keyService->listForApp($app, 100, 0, true)['items'])
            : AppKeyResource::collection(collect());

        $canViewSessions = $user !== null && $user->can('viewSessions', $app);
        $canViewInstallations = $user !== null && $user->can('viewInstallations', $app);

        $sessions = $canViewSessions
            ? AppSessionResource::collection($this->sessionService->listForApp($app, 50)['items'])
            : AppSessionResource::collection(collect());

        $installations = $canViewInstallations
            ? InstallationResource::collection($this->installationService->listForApp($app, 50)['items'])
            : InstallationResource::collection(collect());

        return Inertia::render('apps/settings/index', [
            'app' => new AppResource($app),
            'keys' => $keys,
            'sessions' => $sessions,
            'installations' => $installations,
            // Lets each tab tell "nothing here" from "not allowed to see it"; an empty list
            // alone rendered "No active sessions" or a "Generate one" prompt, and actions
            // the API then refused (403). Every flag is the same policy ability the
            // matching API route authorizes, so the page cannot offer more than the API.
            'can' => [
                'manageKeys' => $canManageKeys,
                // A master key needs more than keys.manage (AppPolicy::manageMasterKeys);
                // without it the page neither offers the type nor rotate and revoke on one.
                'manageMasterKeys' => $canManageKeys && $user->can('manageMasterKeys', $app),
                'viewSessions' => $canViewSessions,
                'revokeSessions' => $user !== null && $user->can('manageSessions', $app),
                'viewInstallations' => $canViewInstallations,
                'deleteInstallations' => $user !== null && $user->can('manageInstallations', $app),
            ],
        ]);
    }
}
