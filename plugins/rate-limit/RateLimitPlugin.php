<?php

namespace Plugins\RateLimit;

use App\Enums\PluginConfigVisibility;
use App\Support\Plugins\BasePlugin;
use Illuminate\Support\Facades\Route;

class RateLimitPlugin extends BasePlugin
{
    public function id(): string
    {
        return 'rate-limit';
    }

    public function name(): string
    {
        return 'Per-App Rate Limit';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function description(): string
    {
        return 'Configure custom rate limits per app.';
    }

    public function category(): string
    {
        return 'rate-limit';
    }

    public function configSchema(): array
    {
        return [
            'requests_per_minute' => PluginConfigVisibility::Public,
        ];
    }

    public function routes(): void
    {
        Route::middleware(['mozia.context'])->prefix('api/apps/{app}')->group(function (): void {
            Route::get('/rate-limit/config', [RateLimitController::class, 'config'])->name('api.rate-limit.config');
        });
    }
}
