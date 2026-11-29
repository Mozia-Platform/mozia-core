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

    /**
     * The payments routes run the SDK middleware stack of the records routes -- address
     * budget, authentication, principal budget -- in the order bootstrap/app.php pins ahead
     * of route-model binding, as search and the analytics export do.
     *
     * They used to run `mozia.context` alone, with no rate limit: any principal of the app,
     * a public client key included, could create PaymentIntents at the provider as fast as
     * it could send requests, and unauthenticated requests were not counted either.
     * `mozia.context` cannot simply be given the limiters: it reads the bound {app} model,
     * so it runs after binding, and the priority list would then put the principal budget
     * in front of authentication, where it sees no principal. `mozia.app-auth` resolves
     * {app} itself and accepts the same three credentials -- session token, app key,
     * Sanctum -- into the same principal, checks the same key capability
     * (`payments.create`, `payments.read`), and refuses a key of another app with 403 as
     * the records routes do.
     */
    public function routes(): void
    {
        Route::middleware(['mozia.throttle-unauthenticated', 'mozia.app-auth', 'mozia.throttle-sdk'])
            ->prefix('api/apps/{app}')
            ->group(function (): void {
                Route::post('/payments/create-intent', [PaymentsController::class, 'createIntent'])->name('api.payments.create-intent');
                Route::get('/payments/config', [PaymentsController::class, 'config'])->name('api.payments.config');
            });
    }
}
