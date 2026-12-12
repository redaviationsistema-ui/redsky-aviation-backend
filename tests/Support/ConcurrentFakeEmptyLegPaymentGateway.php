<?php

namespace Tests\Support;

use App\Modelos\EmptyLegPaymentAttempt;
use App\Modelos\EmptyLegRefund;
use App\Servicios\EmptyLegs\EmptyLegPaymentGateway;
use RuntimeException;

class ConcurrentFakeEmptyLegPaymentGateway implements EmptyLegPaymentGateway
{
    public function createPaymentIntent(array $parameters, string $idempotencyKey): object
    {
        return $this->makeIntent('pi_test_race_'.substr(hash('sha256', $idempotencyKey), 0, 24), $parameters);
    }

    public function retrievePaymentIntent(string $paymentIntentId): object
    {
        $attempt = EmptyLegPaymentAttempt::query()->where('stripe_payment_intent_id', $paymentIntentId)->first();
        if (! $attempt) {
            throw new RuntimeException('fake_payment_intent_not_found');
        }

        $parameters = [
            'amount' => (int) $attempt->amount_requested_minor,
            'currency' => strtolower((string) $attempt->currency),
            'metadata' => [
                'domain' => 'empty_leg',
                'booking_id' => (string) $attempt->booking_id,
                'payment_attempt_id' => (string) $attempt->uuid,
                'purpose' => $attempt->purpose->value,
            ],
        ];
        $intent = $this->makeIntent($paymentIntentId, $parameters);
        if ($attempt->status->value === 'succeeded' || getenv('EMPTY_LEG_RACE_INTENT_SUCCEEDED') === 'true') {
            $intent->status = 'succeeded';
            $intent->amount_received = (int) $attempt->amount_requested_minor;
        }

        return $intent;
    }

    public function findPaymentIntent(string $attemptUuid): ?object
    {
        $attempt = EmptyLegPaymentAttempt::query()->where('uuid', $attemptUuid)->first();

        return $attempt && $attempt->stripe_payment_intent_id
            ? $this->retrievePaymentIntent($attempt->stripe_payment_intent_id)
            : null;
    }

    public function createRefund(array $parameters, string $idempotencyKey): object
    {
        return (object) [
            'id' => 're_test_race_'.substr(hash('sha256', $idempotencyKey), 0, 24),
            'status' => 'succeeded',
            'amount' => (int) $parameters['amount'],
            'currency' => $this->retrievePaymentIntent((string) $parameters['payment_intent'])->currency,
            'payment_intent' => (string) $parameters['payment_intent'],
            'metadata' => (object) $parameters['metadata'],
        ];
    }

    public function retrieveRefund(string $refundId): object
    {
        $refund = EmptyLegRefund::query()->where('stripe_refund_id', $refundId)->firstOrFail();

        return $this->createRefund([
            'payment_intent' => (string) $refund->attempt->stripe_payment_intent_id,
            'amount' => (int) $refund->amount_minor,
            'metadata' => [
                'domain' => 'empty_leg', 'booking_id' => (string) $refund->booking_id,
                'payment_attempt_id' => (string) $refund->attempt->uuid, 'empty_leg_refund_id' => (string) $refund->uuid,
            ],
        ], (string) $refund->stripe_idempotency_key);
    }

    public function findRefund(string $paymentIntentId, string $refundUuid): ?object
    {
        $refund = EmptyLegRefund::query()->where('uuid', $refundUuid)->first();
        if (! $refund || $refund->attempt?->stripe_payment_intent_id !== $paymentIntentId || ! $refund->stripe_refund_id) {
            return null;
        }

        return $this->retrieveRefund((string) $refund->stripe_refund_id);
    }

    private function makeIntent(string $id, array $parameters): object
    {
        return (object) [
            'id' => $id,
            'status' => 'requires_payment_method',
            'amount' => (int) $parameters['amount'],
            'amount_received' => 0,
            'currency' => (string) $parameters['currency'],
            'livemode' => false,
            'created' => time(),
            'client_secret' => $id.'_secret_test_only',
            'metadata' => (object) $parameters['metadata'],
        ];
    }
}
