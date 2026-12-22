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

    public function createPaymentIntent(array $parameters, string $idempotencyKey, string $mode = 'test'): object
    {
        if (! in_array($mode, ['test', 'live'], true)) throw new RuntimeException('fake_payment_mode_invalid');
        $this->createdParameters[] = $parameters;
        if (isset($this->intentKeys[$idempotencyKey])) {
            return $this->intents[$this->intentKeys[$idempotencyKey]];
        }
        $id = 'pi_'.$mode.'_'.count($this->intents).random_int(1000, 9999);
        $intent = (object) [
            'id' => $id, 'object' => 'payment_intent', 'status' => 'requires_payment_method',
            'amount' => (int) $parameters['amount'], 'amount_received' => 0,
            'currency' => (string) $parameters['currency'], 'livemode' => $mode === 'live',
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

    public function retrievePaymentIntent(string $paymentIntentId, ?string $mode = null): object
    {
        if (! isset($this->intents[$paymentIntentId])) {
            throw new RuntimeException('fake_intent_not_found');
        }
        $mode ??= (bool) $this->intents[$paymentIntentId]->livemode ? 'live' : 'test';
        if ((bool) $this->intents[$paymentIntentId]->livemode !== ($mode === 'live')) throw new RuntimeException('fake_intent_mode_mismatch');

        return $this->intents[$paymentIntentId];
    }

    public function findPaymentIntent(string $attemptUuid, ?string $mode = null): ?object
    {
        foreach ($this->intents as $intent) {
            if (($intent->metadata->payment_attempt_id ?? null) === $attemptUuid
                && ($mode === null || (bool) $intent->livemode === ($mode === 'live'))) {
                return $intent;
            }
        }

        return null;
    }

    public function createRefund(array $parameters, string $idempotencyKey, string $mode = 'test'): object
    {
        if ($this->failRefund) {
            throw new RuntimeException('fake_refund_failure');
        }
        if (isset($this->refundKeys[$idempotencyKey])) {
            return $this->refunds[$this->refundKeys[$idempotencyKey]];
        }
        if (! in_array($mode, ['test', 'live'], true)) throw new RuntimeException('fake_payment_mode_invalid');
        $refundId = 're_'.$mode.'_'.count($this->refunds).random_int(1000, 9999);
        $intent = $this->retrievePaymentIntent((string) $parameters['payment_intent'], $mode);
        $refund = (object) [
            'id' => $refundId, 'object' => 'refund', 'status' => 'succeeded',
            'amount' => (int) $parameters['amount'], 'currency' => $intent->currency,
            'payment_intent' => $intent->id, 'metadata' => (object) $parameters['metadata'], 'livemode' => $mode === 'live',
            'failure_reason' => null,
        ];
        $this->refunds[$refundId] = $refund;
        $this->refundKeys[$idempotencyKey] = $refundId;

        return $refund;
    }

    public function retrieveRefund(string $refundId, ?string $mode = null): object
    {
        if (! isset($this->refunds[$refundId])) {
            throw new RuntimeException('fake_refund_not_found');
        }
        $mode ??= (bool) ($this->refunds[$refundId]->livemode ?? false) ? 'live' : 'test';
        if ((bool) ($this->refunds[$refundId]->livemode ?? false) !== ($mode === 'live')) throw new RuntimeException('fake_refund_mode_mismatch');

        return $this->refunds[$refundId];
    }

    public function findRefund(string $paymentIntentId, string $refundUuid, ?string $mode = null): ?object
    {
        foreach ($this->refunds as $refund) {
            if ($refund->payment_intent === $paymentIntentId
                && ($mode === null || (bool) ($refund->livemode ?? false) === ($mode === 'live'))
                && ($refund->metadata->empty_leg_refund_id ?? null) === $refundUuid) {
                return $refund;
            }
        }

        return null;
    }
}
