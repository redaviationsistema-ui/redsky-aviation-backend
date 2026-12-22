<?php

namespace Tests\Support;

use App\Modelos\EmptyLegPaymentAttempt;
use App\Modelos\EmptyLegRefund;
use App\Servicios\EmptyLegs\EmptyLegPaymentGateway;
use RuntimeException;

class ConcurrentFakeEmptyLegPaymentGateway implements EmptyLegPaymentGateway
{
    public function createPaymentIntent(array $parameters, string $idempotencyKey, string $mode): object
    {
        return $this->makeIntent('pi_'.$mode.'_race_'.substr(hash('sha256', $idempotencyKey), 0, 24), $parameters, $mode);
    }

    public function retrievePaymentIntent(string $paymentIntentId, ?string $mode = null): object
    {
        $attempt = EmptyLegPaymentAttempt::query()->where('stripe_payment_intent_id', $paymentIntentId)->first();
        if (! $attempt) {
            throw new RuntimeException('fake_payment_intent_not_found');
        }
        $mode ??= (string) $attempt->stripe_mode;

        $parameters = [
            'amount' => (int) $attempt->amount_requested_minor,
            'currency' => strtolower((string) $attempt->currency),
            'metadata' => [
                'domain' => 'empty_leg',
                'booking_id' => (string) $attempt->booking_id,
                'payment_attempt_id' => (string) $attempt->uuid,
                'purpose' => $attempt->purpose->value,
                'payment_mode' => (string) $attempt->stripe_mode,
                'financial_scope' => (string) $attempt->financial_scope,
            ],
        ];
        $intent = $this->makeIntent($paymentIntentId, $parameters, $mode);
        if ($attempt->status->value === 'succeeded' || getenv('EMPTY_LEG_RACE_INTENT_SUCCEEDED') === 'true') {
            $intent->status = 'succeeded';
            $intent->amount_received = (int) $attempt->amount_requested_minor;
        }

        return $intent;
    }

    public function findPaymentIntent(string $attemptUuid, string $mode): ?object
    {
        $attempt = EmptyLegPaymentAttempt::query()->where('uuid', $attemptUuid)->first();

        return $attempt && $attempt->stripe_payment_intent_id
            ? $this->retrievePaymentIntent($attempt->stripe_payment_intent_id, $mode)
            : null;
    }

    public function createRefund(array $parameters, string $idempotencyKey, string $mode): object
    {
        return (object) [
            'id' => 're_test_race_'.substr(hash('sha256', $idempotencyKey), 0, 24),
            'status' => 'succeeded',
            'amount' => (int) $parameters['amount'],
            'currency' => $this->retrievePaymentIntent((string) $parameters['payment_intent'], $mode)->currency,
            'payment_intent' => (string) $parameters['payment_intent'],
            'metadata' => (object) $parameters['metadata'],
            'livemode' => $mode === 'live',
        ];
    }

    public function retrieveRefund(string $refundId, string $mode): object
    {
        $refund = EmptyLegRefund::query()->where('stripe_refund_id', $refundId)->firstOrFail();

        return $this->createRefund([
            'payment_intent' => (string) $refund->attempt->stripe_payment_intent_id,
            'amount' => (int) $refund->amount_minor,
            'metadata' => [
                'domain' => 'empty_leg', 'booking_id' => (string) $refund->booking_id,
                'payment_attempt_id' => (string) $refund->attempt->uuid, 'empty_leg_refund_id' => (string) $refund->uuid,
                'payment_mode' => (string) $refund->attempt->stripe_mode,
                'financial_scope' => (string) $refund->attempt->financial_scope,
            ],
        ], (string) $refund->stripe_idempotency_key, $mode);
    }

    public function findRefund(string $paymentIntentId, string $refundUuid, string $mode): ?object
    {
        $refund = EmptyLegRefund::query()->where('uuid', $refundUuid)->first();
        if (! $refund || $refund->attempt?->stripe_payment_intent_id !== $paymentIntentId || ! $refund->stripe_refund_id) {
            return null;
        }

        return $this->retrieveRefund((string) $refund->stripe_refund_id, $mode);
    }

    private function makeIntent(string $id, array $parameters, string $mode): object
    {
        return (object) [
            'id' => $id,
            'status' => 'requires_payment_method',
            'amount' => (int) $parameters['amount'],
            'amount_received' => 0,
            'currency' => (string) $parameters['currency'],
            'livemode' => $mode === 'live',
            'created' => time(),
            'client_secret' => $id.'_secret_test_only',
            'metadata' => (object) $parameters['metadata'],
        ];
    }
}
