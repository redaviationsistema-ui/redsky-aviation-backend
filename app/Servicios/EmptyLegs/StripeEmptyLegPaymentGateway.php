<?php

namespace App\Servicios\EmptyLegs;

use App\Servicios\Pagos\StripePaymentGateway;

class StripeEmptyLegPaymentGateway implements EmptyLegPaymentGateway
{
    public function __construct(private readonly StripePaymentGateway $stripe) {}

    public function createPaymentIntent(array $parameters, string $idempotencyKey, string $mode): object
    {
        return $this->stripe->createPaymentIntent($parameters, $idempotencyKey, $mode);
    }

    public function retrievePaymentIntent(string $paymentIntentId, string $mode): object
    {
        return $this->stripe->retrievePaymentIntent($paymentIntentId, $mode);
    }

    public function findPaymentIntent(string $attemptUuid, string $mode): ?object
    {
        $query = "metadata['payment_attempt_id']:'".addslashes($attemptUuid)."'";
        $results = $this->stripe->client($mode)->paymentIntents->search(['query' => $query, 'limit' => 2]);
        $matches = $results->data ?? [];
        if (count($matches) > 1) {
            throw new \RuntimeException('Multiple Stripe PaymentIntents match one Empty Leg attempt.');
        }

        return $matches[0] ?? null;
    }

    public function createRefund(array $parameters, string $idempotencyKey, string $mode): object
    {
        return $this->stripe->createRefund($parameters, $idempotencyKey, $mode);
    }

    public function retrieveRefund(string $refundId, string $mode): object
    {
        return $this->stripe->retrieveRefund($refundId, $mode);
    }

    public function findRefund(string $paymentIntentId, string $refundUuid, string $mode): ?object
    {
        $refunds = $this->stripe->client($mode)->refunds->all(['payment_intent' => $paymentIntentId, 'limit' => 100]);
        foreach ($refunds->data as $refund) {
            if (($refund->metadata->empty_leg_refund_id ?? null) === $refundUuid) {
                return $refund;
            }
        }

        return null;
    }
}
