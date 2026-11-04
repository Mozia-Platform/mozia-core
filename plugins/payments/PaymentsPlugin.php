<?php

namespace Plugins\Payments;

use App\Enums\PluginConfigVisibility;
use App\Support\Plugins\BasePlugin;
use Illuminate\Support\Facades\Route;

class PaymentsPlugin extends BasePlugin
{
    public function id(): string
    {
        return 'payments';
    }

    public function name(): string
    {
        return 'Payments (Stripe)';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function description(): string
    {
        return 'Stripe payment integration.';
    }

    public function category(): string
    {
        return 'payments';
    }

    public function configSchema(): array
    {
        return [
            'stripe_publishable_key' => PluginConfigVisibility::Public,
            'stripe_secret_key' => PluginConfigVisibility::Secret,
        ];
    }

    public function routes(): void
    {
        Route::middleware(['mozia.context'])->prefix('api/apps/{app}')->group(function (): void {
            Route::post('/payments/create-intent', [PaymentsController::class, 'createIntent'])->name('api.payments.create-intent');
            Route::get('/payments/config', [PaymentsController::class, 'config'])->name('api.payments.config');
        });
    }
}
