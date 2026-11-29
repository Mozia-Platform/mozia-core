<?php

namespace Plugins\Search;

use App\Support\Plugins\BasePlugin;
use Illuminate\Support\Facades\Route;

class SearchPlugin extends BasePlugin
{
    public function id(): string
    {
        return 'search';
    }

    public function name(): string
    {
        return 'Full-Text Search';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function description(): string
    {
        return 'Full-text search across records in your collections.';
    }

    public function category(): string
    {
        return 'search';
    }

    /**
     * A1: search runs the SDK middleware stack of the records routes -- address budget,
     * authentication, principal budget -- in the order bootstrap/app.php pins ahead of
     * route-model binding.
     *
     * It used to run `mozia.context` alone and so had no rate limit at all, on the one
     * route that reads every collection of an app. `mozia.context` cannot simply be given
     * the limiters: it reads the bound {app} model, so it runs after binding, and the
     * priority list would then put the principal budget in front of authentication, where
     * it sees no principal. `mozia.app-auth` resolves {app} itself and accepts the same
     * three credentials -- session token, app key, Sanctum -- into the same principal.
     */
    public function routes(): void
    {
        Route::middleware(['mozia.throttle-unauthenticated', 'mozia.app-auth', 'mozia.throttle-sdk'])
            ->prefix('api/apps/{app}')
            ->group(function (): void {
                Route::get('/search', [SearchController::class, 'search'])->name('api.search');
            });
    }
}
