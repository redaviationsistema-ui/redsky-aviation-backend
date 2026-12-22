<?php

namespace App\Servicios\EmptyLegs;

interface EmptyLegPaymentGateway
{
    public function createPaymentIntent(array $parameters, string $idempotencyKey, string $mode): object;

    public function retrievePaymentIntent(string $paymentIntentId, string $mode): object;

    public function findPaymentIntent(string $attemptUuid, string $mode): ?object;

    public function createRefund(array $parameters, string $idempotencyKey, string $mode): object;

    public function retrieveRefund(string $refundId, string $mode): object;

    public function findRefund(string $paymentIntentId, string $refundUuid, string $mode): ?object;
}
