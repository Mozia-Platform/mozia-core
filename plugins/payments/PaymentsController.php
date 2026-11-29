<?php

namespace Plugins\Payments;

use App\Http\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Apps\app\Models\App;

class PaymentsController extends Controller
{
    use ApiResponse;

    /**
     * GET /api/apps/{app}/payments/config
     */
    public function config(App $app): JsonResponse
    {
        $plugin = $app->plugins()->where('plugin_id', 'payments')->where('enabled', true)->first();
        if (! $plugin) {
            return $this->forbiddenResponse('Payments plugin not enabled.');
        }

        $config = $plugin->config ?? [];
        $stripeKey = $config['stripe_publishable_key'] ?? null;

        return $this->successResponse([
            'enabled' => true,
            'stripe_publishable_key' => $stripeKey ? substr($stripeKey, 0, 12).'...' : null,
        ]);
    }

    /**
     * POST /api/apps/{app}/payments/create-intent
     *
     * Creates a Stripe PaymentIntent. Requires stripe_secret_key in plugin config.
     *
     * Only a request that has passed the address budget, authentication (keys need
     * `payments.create`), the principal budget, the plugin check and validation reaches
     * the provider: every refusal before that point answers without calling Stripe.
     */
    public function createIntent(Request $request, App $app, StripePaymentIntents $payments): JsonResponse
    {
        $plugin = $app->plugins()->where('plugin_id', 'payments')->where('enabled', true)->first();
        if (! $plugin) {
            return $this->forbiddenResponse('Payments plugin not enabled.');
        }

        // Amount (whole number of the smallest unit, 50 to 99999999, three-decimal
        // currencies ending in 0), ISO 4217 currency and metadata limits: 422 before the
        // provider is called. See PaymentIntentRules.
        $request->validate(PaymentIntentRules::rules($request->input('currency')));

        // REL-06: an unavailable integration is a 501/503 with a code, not a 500. The
        // operator-facing cause (which package or key) goes to mozia:deployment-check.
        if (! $payments->available()) {
            return $this->errorResponse('Payments are not available on this server.', status: 501, code: 'PAYMENTS_UNAVAILABLE');
        }

        $secretKey = $plugin->config['stripe_secret_key'] ?? null;
        if (! $secretKey) {
            return $this->errorResponse('Payments are not configured for this app.', status: 503, code: 'PAYMENTS_NOT_CONFIGURED');
        }

        try {
            $intent = $payments->create($secretKey, [
                'amount' => PaymentIntentRules::amount($request->input('amount')),
                'currency' => PaymentIntentRules::currency($request->input('currency')),
                'metadata' => array_merge($request->input('metadata', []), ['app_id' => (string) $app->id]),
            ]);

            return $this->successResponse([
                'client_secret' => $intent['client_secret'],
                'id' => $intent['id'],
            ]);
        } catch (\Stripe\Exception\ApiErrorException) {
            return $this->errorResponse('Payment provider rejected the request.', status: 400);
        }
    }
}
