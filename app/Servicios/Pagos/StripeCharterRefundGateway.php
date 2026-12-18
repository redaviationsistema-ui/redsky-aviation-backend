<?php

namespace App\Servicios\Pagos;

use Stripe\StripeClient;

class StripeCharterRefundGateway implements CharterStripeRefundGateway
{
    public function createRefund(array $parameters, string $idempotencyKey): object
    {
        $client = new StripeClient((string) config('services.stripe.secret'));
        return $client->refunds->create($parameters, ['idempotency_key' => $idempotencyKey]);
    }

    public function retrievePaymentIntent(string $id): object
    {
        $client = new StripeClient((string) config('services.stripe.secret'));
        return $client->paymentIntents->retrieve($id, []);
    }
}
