<?php

namespace App\Servicios\Pagos;

interface CharterStripeRefundGateway
{
    public function retrievePaymentIntent(string $id, string $mode): object;
    public function createRefund(array $parameters, string $idempotencyKey, string $mode): object;
}
