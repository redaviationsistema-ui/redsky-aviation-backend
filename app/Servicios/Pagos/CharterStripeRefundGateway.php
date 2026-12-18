<?php

namespace App\Servicios\Pagos;

interface CharterStripeRefundGateway
{
    public function retrievePaymentIntent(string $id): object;
    public function createRefund(array $parameters, string $idempotencyKey): object;
}
