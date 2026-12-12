<?php

namespace App\Servicios\EmptyLegs;

interface EmptyLegPaymentGateway
{
    public function createPaymentIntent(array $parameters, string $idempotencyKey): object;

    public function retrievePaymentIntent(string $paymentIntentId): object;

    public function findPaymentIntent(string $attemptUuid): ?object;

    public function createRefund(array $parameters, string $idempotencyKey): object;

    public function retrieveRefund(string $refundId): object;

    public function findRefund(string $paymentIntentId, string $refundUuid): ?object;
}
