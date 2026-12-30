<?php

namespace App\Servicios\Pagos;

class StripeCharterRefundGateway implements CharterStripeRefundGateway
{
    public function __construct(private readonly StripePaymentGateway $stripe) {}

    public function createRefund(array $parameters, string $idempotencyKey, string $mode): object
    {
        return $this->stripe->createRefund($parameters, $idempotencyKey, $mode);
    }

    public function retrievePaymentIntent(string $id, string $mode): object
    {
        return $this->stripe->retrievePaymentIntent($id, $mode);
    }
}
