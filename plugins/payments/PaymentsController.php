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
     */
    public function createIntent(Request $request, App $app): JsonResponse
    {
        $plugin = $app->plugins()->where('plugin_id', 'payments')->where('enabled', true)->first();
        if (! $plugin) {
            return $this->forbiddenResponse('Payments plugin not enabled.');
        }

        $request->validate([
            'amount' => ['required', 'integer', 'min:50'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'metadata' => ['sometimes', 'array'],
        ]);

        // REL-06: an unavailable integration is a 501/503 with a code, not a 500. The
        // operator-facing cause (which package or key) goes to mozia:deployment-check.
        if (! class_exists(\Stripe\Stripe::class)) {
            return $this->errorResponse('Payments are not available on this server.', status: 501, code: 'PAYMENTS_UNAVAILABLE');
        }

        $secretKey = $plugin->config['stripe_secret_key'] ?? null;
        if (! $secretKey) {
            return $this->errorResponse('Payments are not configured for this app.', status: 503, code: 'PAYMENTS_NOT_CONFIGURED');
        }

        try {
            \Stripe\Stripe::setApiKey($secretKey);
            $intent = \Stripe\PaymentIntent::create([
                'amount' => $request->input('amount'),
                'currency' => $request->input('currency', 'usd'),
                'metadata' => array_merge($request->input('metadata', []), ['app_id' => (string) $app->id]),
            ]);

            return $this->successResponse([
                'client_secret' => $intent->client_secret,
                'id' => $intent->id,
            ]);
        } catch (\Stripe\Exception\ApiErrorException) {
            return $this->errorResponse('Payment provider rejected the request.', status: 400);
        }
    }
}
