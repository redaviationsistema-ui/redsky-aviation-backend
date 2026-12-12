<?php

namespace Tests\Support;

use App\Servicios\EmptyLegs\EmptyLegPaymentGateway;
use RuntimeException;
use Stripe\Exception\ApiConnectionException;

class FakeEmptyLegPaymentGateway implements EmptyLegPaymentGateway
{
    public array $intents = [];

    public array $refunds = [];

    public array $intentKeys = [];

    public array $refundKeys = [];

    public bool $failRefund = false;

    public bool $timeoutAfterCreate = false;

    public array $createdParameters = [];

    public function createPaymentIntent(array $parameters, string $idempotencyKey): object
    {
        $this->createdParameters[] = $parameters;
        if (isset($this->intentKeys[$idempotencyKey])) {
            return $this->intents[$this->intentKeys[$idempotencyKey]];
        }
        $id = 'pi_test_'.count($this->intents).random_int(1000, 9999);
        $intent = (object) [
            'id' => $id, 'object' => 'payment_intent', 'status' => 'requires_payment_method',
            'amount' => (int) $parameters['amount'], 'amount_received' => 0,
            'currency' => (string) $parameters['currency'], 'livemode' => false,
            'created' => now('UTC')->timestamp, 'client_secret' => $id.'_secret_test_only',
            'metadata' => (object) $parameters['metadata'], 'last_payment_error' => null,
        ];
        $this->intents[$id] = $intent;
        $this->intentKeys[$idempotencyKey] = $id;

        if ($this->timeoutAfterCreate) {
            $this->timeoutAfterCreate = false;
            throw ApiConnectionException::factory('simulated response loss after Stripe accepted the request');
        }

        return $intent;
    }

    public function retrievePaymentIntent(string $paymentIntentId): object
    {
        if (! isset($this->intents[$paymentIntentId])) {
            throw new RuntimeException('fake_intent_not_found');
        }

        return $this->intents[$paymentIntentId];
    }

    public function findPaymentIntent(string $attemptUuid): ?object
    {
        foreach ($this->intents as $intent) {
            if (($intent->metadata->payment_attempt_id ?? null) === $attemptUuid) {
                return $intent;
            }
        }

        return null;
    }

    public function createRefund(array $parameters, string $idempotencyKey): object
    {
        if ($this->failRefund) {
            throw new RuntimeException('fake_refund_failure');
        }
        if (isset($this->refundKeys[$idempotencyKey])) {
            return $this->refunds[$this->refundKeys[$idempotencyKey]];
        }
        $refundId = 're_test_'.count($this->refunds).random_int(1000, 9999);
        $intent = $this->retrievePaymentIntent((string) $parameters['payment_intent']);
        $refund = (object) [
            'id' => $refundId, 'object' => 'refund', 'status' => 'succeeded',
            'amount' => (int) $parameters['amount'], 'currency' => $intent->currency,
            'payment_intent' => $intent->id, 'metadata' => (object) $parameters['metadata'],
            'failure_reason' => null,
        ];
        $this->refunds[$refundId] = $refund;
        $this->refundKeys[$idempotencyKey] = $refundId;

        return $refund;
    }

    public function retrieveRefund(string $refundId): object
    {
        if (! isset($this->refunds[$refundId])) {
            throw new RuntimeException('fake_refund_not_found');
        }

        return $this->refunds[$refundId];
    }

    public function findRefund(string $paymentIntentId, string $refundUuid): ?object
    {
        foreach ($this->refunds as $refund) {
            if ($refund->payment_intent === $paymentIntentId
                && ($refund->metadata->empty_leg_refund_id ?? null) === $refundUuid) {
                return $refund;
            }
        }

        return null;
    }
}
