<?php

namespace App\Servicios\Pagos;

use Stripe\StripeClient;

class StripeCharterRefundGateway implements CharterStripeRefundGateway
{
    public function __construct(private readonly CharterStripeModeResolver $modeResolver) {}

    public function createRefund(array $parameters, string $idempotencyKey, string $mode): object
    {
        $client = new StripeClient($this->modeResolver->secretKey($mode));
        return $client->refunds->create($parameters, ['idempotency_key' => $idempotencyKey]);
    }

    public function retrievePaymentIntent(string $id, string $mode): object
    {
        $client = new StripeClient($this->modeResolver->secretKey($mode));
        return $client->paymentIntents->retrieve($id, []);
    }
}
