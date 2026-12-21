<?php

namespace App\Servicios\EmptyLegs;

use Stripe\StripeClient;

class StripeEmptyLegPaymentGateway implements EmptyLegPaymentGateway
{
    private function client(): StripeClient
    {
        $key = (string) config('services.stripe.secret');
        $mode = app()->environment('production') ? 'live' : 'test';
        abort_unless(preg_match('/^(sk|rk)_'.$mode.'_/', $key) === 1, 503, 'Stripe credentials do not match the application environment.');

        return new StripeClient($key);
    }

    public function createPaymentIntent(array $parameters, string $idempotencyKey): object
    {
        return $this->client()->paymentIntents->create($parameters, ['idempotency_key' => $idempotencyKey]);
    }

    public function retrievePaymentIntent(string $paymentIntentId): object
    {
        return $this->client()->paymentIntents->retrieve($paymentIntentId, []);
    }

    public function findPaymentIntent(string $attemptUuid): ?object
    {
        $query = "metadata['payment_attempt_id']:'".addslashes($attemptUuid)."'";
        $results = $this->client()->paymentIntents->search(['query' => $query, 'limit' => 2]);
        $matches = $results->data ?? [];
        if (count($matches) > 1) {
            throw new \RuntimeException('Multiple Stripe PaymentIntents match one Empty Leg attempt.');
        }

        return $matches[0] ?? null;
    }

    public function createRefund(array $parameters, string $idempotencyKey): object
    {
        return $this->client()->refunds->create($parameters, ['idempotency_key' => $idempotencyKey]);
    }

    public function retrieveRefund(string $refundId): object
    {
        return $this->client()->refunds->retrieve($refundId, []);
    }

    public function findRefund(string $paymentIntentId, string $refundUuid): ?object
    {
        $refunds = $this->client()->refunds->all(['payment_intent' => $paymentIntentId, 'limit' => 100]);
        foreach ($refunds->data as $refund) {
            if (($refund->metadata->empty_leg_refund_id ?? null) === $refundUuid) {
                return $refund;
            }
        }

        return null;
    }
}
