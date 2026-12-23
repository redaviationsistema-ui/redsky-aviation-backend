<?php

namespace App\Servicios\EmptyLegs;

use Stripe\StripeClient;
use App\Servicios\Pagos\FinancialEnvironmentIdentityResolver;

class StripeEmptyLegPaymentGateway implements EmptyLegPaymentGateway
{
    private function client(string $mode): StripeClient
    {
        abort_unless(in_array($mode, ['test', 'live'], true), 503, 'Stripe payment mode is invalid.');
        abort_unless(config('financial_environment.environment') !== 'demo' || $mode === 'test',
            503, 'FINANCIAL_DEMO_LIVE_PAYMENT_FORBIDDEN');
        if ($mode === 'test' && config('financial_environment.environment') === 'demo') {
            app(FinancialEnvironmentIdentityResolver::class)->assertDemoIdentity();
        }
        $key = (string) config($mode === 'test' ? 'services.stripe.test_secret' : 'services.stripe.secret');
        abort_unless(preg_match('/^(?:sk|rk)_'.preg_quote($mode, '/').'_[A-Za-z0-9]+$/', $key) === 1,
            503, 'Stripe credentials do not match the persisted payment mode.');

        return new StripeClient($key);
    }

    public function createPaymentIntent(array $parameters, string $idempotencyKey, string $mode): object
    {
        return $this->client($mode)->paymentIntents->create($parameters, ['idempotency_key' => $idempotencyKey]);
    }

    public function retrievePaymentIntent(string $paymentIntentId, string $mode): object
    {
        return $this->client($mode)->paymentIntents->retrieve($paymentIntentId, []);
    }

    public function findPaymentIntent(string $attemptUuid, string $mode): ?object
    {
        $query = "metadata['payment_attempt_id']:'".addslashes($attemptUuid)."'";
        $results = $this->client($mode)->paymentIntents->search(['query' => $query, 'limit' => 2]);
        $matches = $results->data ?? [];
        if (count($matches) > 1) {
            throw new \RuntimeException('Multiple Stripe PaymentIntents match one Empty Leg attempt.');
        }

        return $matches[0] ?? null;
    }

    public function createRefund(array $parameters, string $idempotencyKey, string $mode): object
    {
        return $this->client($mode)->refunds->create($parameters, ['idempotency_key' => $idempotencyKey]);
    }

    public function retrieveRefund(string $refundId, string $mode): object
    {
        return $this->client($mode)->refunds->retrieve($refundId, []);
    }

    public function findRefund(string $paymentIntentId, string $refundUuid, string $mode): ?object
    {
        $refunds = $this->client($mode)->refunds->all(['payment_intent' => $paymentIntentId, 'limit' => 100]);
        foreach ($refunds->data as $refund) {
            if (($refund->metadata->empty_leg_refund_id ?? null) === $refundUuid) {
                return $refund;
            }
        }

        return null;
    }
}
