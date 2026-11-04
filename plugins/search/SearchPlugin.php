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

    public function routes(): void
    {
        Route::middleware(['mozia.context'])
            ->prefix('api/apps/{app}')
            ->group(function (): void {
                Route::get('/search', [SearchController::class, 'search'])->name('api.search');
            });
    }
}
