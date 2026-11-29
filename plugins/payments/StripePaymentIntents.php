<?php

namespace Plugins\Payments;

/**
 * The one place the payments plugin talks to Stripe.
 *
 * Resolved from the container for each request, so a test can bind a fake and count the
 * calls that would have reached the provider. Core does not ship stripe/stripe-php; without
 * it, available() is false and nothing here is called.
 */
class StripePaymentIntents
{
    public function available(): bool
    {
        return class_exists(\Stripe\Stripe::class);
    }

    /**
     * Create a PaymentIntent with the app's secret key.
     *
     * @param  array<string, mixed>  $params
     * @return array{client_secret: string|null, id: string}
     *
     * @throws \Stripe\Exception\ApiErrorException when Stripe rejects the request
     */
    public function create(string $secretKey, array $params): array
    {
        \Stripe\Stripe::setApiKey($secretKey);
        $intent = \Stripe\PaymentIntent::create($params);

        return [
            'client_secret' => $intent->client_secret,
            'id' => $intent->id,
        ];
    }
}
