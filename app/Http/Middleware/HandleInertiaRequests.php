<?php

namespace App\Http\Middleware;

use App\Services\Push\PushService;
use App\Support\Database\Dialect\DialectResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Middleware;
use Modules\Apps\app\Models\App;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $user,
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            'userApps' => fn () => $user
                ? App::query()
                    ->where('owner_id', $user->id)
                    ->orWhereHas('users', fn ($q) => $q->where('user_id', $user->id))
                    ->select(['id', 'name', 'slug'])
                    ->orderBy('name')
                    ->get()
                    ->toArray()
                : [],
            'currentAppId' => fn () => $this->resolveCurrentAppId($request),
            // REL-06: what the Dashboard may offer. The server refuses the rest regardless;
            // this only keeps the UI from presenting it as available.
            'features' => fn (): array => [
                'push' => app(PushService::class)->isAvailable(),
                'webhooks' => (bool) config('mozia.webhooks.available'),
                'lifecycleHooks' => (bool) config('mozia.lifecycle_hooks.available'),
                'functions' => (bool) config('mozia.functions.available'),
                'cloudCode' => false,
                'devtools' => (bool) config('mozia.devtools.enabled'),
            ],
            // Stage 2 (D5, D7): the engine and what it can do, so the Dashboard can say
            // where `indexed` creates no index. Deployment metadata: signed-in users only,
            // and never part of the public API.
            'database' => fn (): ?array => $user ? $this->databaseProfile() : null,
        ];
    }

    /**
     * @return array{engine: string, label: string, capabilities: array<string, bool>}
     */
    protected function databaseProfile(): array
    {
        $dialect = app(DialectResolver::class)->for(DB::connection());

        return [
            'engine' => $dialect->engine()->value,
            'label' => $dialect->engine()->label(),
            'capabilities' => $dialect->capabilities()->toArray(),
        ];
    }

    /**
     * Resolve the current app ID from the URL if we're viewing an app page.
     */
    protected function resolveCurrentAppId(Request $request): ?int
    {
        $app = $request->route('app');

        if ($app instanceof App) {
            return $app->id;
        }

        if (is_numeric($app)) {
            return (int) $app;
        }

        // Try to extract from the URL path (e.g. /apps/5/collections)
        if (preg_match('#^/apps/(\d+)#', $request->path(), $matches)) {
            return (int) $matches[1];
        }

        return null;
    }
}
