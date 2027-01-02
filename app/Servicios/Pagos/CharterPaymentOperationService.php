<?php

namespace App\Servicios\Pagos;

use App\Modelos\CharterPaymentOperation;
use App\Modelos\Pago;
use App\Modelos\Reserva;
use App\Modelos\SolicitudVuelo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CharterPaymentOperationService
{
    public function __construct(private readonly CharterStripeModeResolver $modeResolver) {}
    public function acquire(
        Reserva $reservation,
        SolicitudVuelo $flightRequest,
        int $userId,
        string $channel,
        int $amountMinor,
        string $currency,
        array $requestPayload,
    ): array {
        return DB::transaction(function () use ($reservation, $flightRequest, $userId, $channel, $amountMinor, $currency, $requestPayload) {
            $lockedReservation = Reserva::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            $currency = strtoupper(trim($currency));
            $snapshotAmount = (int) round(((float) data_get($lockedReservation->commercial_snapshot, 'total_amount', 0)) * 100);
            $snapshotCurrency = strtoupper((string) data_get($lockedReservation->commercial_snapshot, 'currency', ''));
            if ($amountMinor < 1 || ! preg_match('/^[A-Z]{3}$/', $currency)
                || $amountMinor !== $snapshotAmount || $currency !== $snapshotCurrency
                || (int) $lockedReservation->flight_request_id !== (int) $flightRequest->id
                || (int) $lockedReservation->client_id !== $userId
                || (int) $flightRequest->client_id !== $userId) {
                return ['conflict' => 'CHARTER_OBLIGATION_AMOUNT_CURRENCY_OR_IDENTITY_INVALID'];
            }
            if (DB::table('charter_payment_exceptions')->where('reservation_id', $lockedReservation->id)
                ->where('status', 'open')->exists()) {
                return ['conflict' => 'FINANCIAL_REVIEW_REQUIRED'];
            }
            if (Pago::query()->where('reservation_id', $lockedReservation->id)->where('status', 'paid')
                ->where('provider', 'manual')->lockForUpdate()->exists()) {
                return ['conflict' => 'OBLIGATION_ALREADY_COVERED'];
            }
            $snapshotHash = trim((string) $lockedReservation->commercial_snapshot_hash);
            $obligationFingerprint = hash('sha256', implode('|', [
                $lockedReservation->id,
                $snapshotHash,
                $amountMinor,
                strtoupper($currency),
            ]));

            $createdNewOperation = false;
            $operation = CharterPaymentOperation::query()
                ->where('reservation_id', $lockedReservation->id)
                ->where('obligation_fingerprint', $obligationFingerprint)
                ->orderByDesc('generation')
                ->lockForUpdate()
                ->first();

            if (! $operation) {
                if (! CharterPaymentWriteSwitch::enabled()) {
                    return ['conflict' => 'PAYMENT_WRITES_DISABLED'];
                }
                try {
                    $scope = $this->modeResolver->forNewOperation($lockedReservation, $userId);
                } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
                    return ['conflict' => (string) $exception->getMessage()];
                }
                $otherActiveOperation = CharterPaymentOperation::query()
                    ->where('reservation_id', $lockedReservation->id)
                    ->whereIn('state', ['creating', 'uncertain', 'pending'])
                    ->lockForUpdate()
                    ->first();
                if ($otherActiveOperation) {
                    return ['conflict' => 'PAYMENT_OPERATION_ACTIVE', 'operation' => $otherActiveOperation];
                }

                $operation = $this->newOperation(
                    $lockedReservation,
                    $flightRequest,
                    $userId,
                    $channel,
                    $obligationFingerprint,
                    $amountMinor,
                    $currency,
                    $requestPayload,
                    1,
                    $scope,
                );
                $createdNewOperation = true;
            } else {
                try {
                    $scope = $this->modeResolver->forStoredOperation($operation);
                } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
                    return ['conflict' => (string) $exception->getMessage(), 'operation' => $operation];
                }
                if ((int) $operation->user_id !== $userId || (int) $operation->reservation_id !== (int) $lockedReservation->id
                    || (int) $operation->flight_request_id !== (int) $flightRequest->id
                    || (int) $operation->amount_minor !== $amountMinor
                    || strtoupper((string) $operation->currency) !== strtoupper($currency)) {
                    return ['conflict' => 'PAYMENT_OPERATION_IDENTITY_MISMATCH', 'operation' => $operation];
                }
            }

            if ($operation && ! $createdNewOperation && in_array($operation->state, ['creating', 'uncertain'], true)) {
                // Replaying a persisted Stripe request can still create a charge. Never recover
                // by calling Stripe while the server-side write switch is closed.
                if (! CharterPaymentWriteSwitch::enabled()) {
                    return ['conflict' => 'PAYMENT_WRITES_DISABLED', 'operation' => $operation];
                }
                if ($operation->channel !== $channel) {
                    return ['conflict' => 'PAYMENT_CHANNEL_ALREADY_ACTIVE', 'operation' => $operation];
                }
                if (! $operation->last_attempt_at || $operation->last_attempt_at->lt(now()->subHours(23))) {
                    return ['conflict' => 'PAYMENT_OPERATION_REQUIRES_RECONCILIATION', 'operation' => $operation];
                }

                // Recovery replays precisely the persisted request with the same server key.
                $operation->forceFill(['state' => 'creating', 'last_attempt_at' => now(), 'last_error' => null])->save();

                return ['operation' => $operation->fresh(), 'should_call_stripe' => true];
            } elseif (! $createdNewOperation && $operation->state === 'pending') {
                if ($operation->channel !== $channel) {
                    return ['conflict' => 'PAYMENT_CHANNEL_ALREADY_ACTIVE', 'operation' => $operation];
                }

                return ['operation' => $operation, 'should_call_stripe' => false];
            } elseif (! $createdNewOperation
                && $operation->state === 'succeeded'
                && $operation->stripe_mode === 'test'
                && data_get($operation->response_payload, 'test_result.result') === 'simulated_success'
                && data_get($operation->response_payload, 'test_result.commercial_settlement') === false) {
                if (! CharterPaymentWriteSwitch::enabled()) {
                    return ['conflict' => 'PAYMENT_WRITES_DISABLED', 'operation' => $operation];
                }
                try {
                    $scope = $this->modeResolver->forNewOperation($lockedReservation, $userId);
                } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
                    return ['conflict' => (string) $exception->getMessage(), 'operation' => $operation];
                }
                // Do not create another TEST charge after a completed simulation.
                // A new generation is valid only when server policy has moved this
                // real reservation to LIVE.
                if ($scope['mode'] !== 'live') {
                    return ['conflict' => 'CHARTER_TEST_SIMULATION_ALREADY_COMPLETED', 'operation' => $operation];
                }
                $nextOperation = $this->newOperation(
                    $lockedReservation,
                    $flightRequest,
                    $userId,
                    $channel,
                    $obligationFingerprint,
                    $amountMinor,
                    $currency,
                    $requestPayload,
                    $operation->generation + 1,
                    $scope,
                );
                $payment = Pago::query()->create([
                    'user_id' => $userId,
                    'reservation_id' => $lockedReservation->id,
                    'flight_request_id' => $flightRequest->id,
                    'payment_type' => 'reservation',
                    'amount' => number_format($amountMinor / 100, 2, '.', ''),
                    'currency' => strtoupper($currency),
                    'provider' => 'stripe',
                    'status' => 'pending',
                    'stripe_mode' => $nextOperation->stripe_mode,
                    'livemode' => $nextOperation->livemode,
                    'gateway_response' => ['charter_operation_id' => $nextOperation->id, 'generation' => $nextOperation->generation],
                ]);
                $nextOperation->forceFill(['payment_id' => $payment->id])->save();
                $nextPayload = $this->attachOperationIdentity($nextOperation, $requestPayload);
                $nextOperation->forceFill(['request_payload' => $nextPayload])->save();

                return ['operation' => $nextOperation->fresh(), 'should_call_stripe' => true];
            } elseif (! $createdNewOperation && $operation->state === 'confirmed_not_chargeable') {
                if (! CharterPaymentWriteSwitch::enabled()) {
                    return ['conflict' => 'PAYMENT_WRITES_DISABLED', 'operation' => $operation];
                }
                try {
                    $scope = $this->modeResolver->forNewOperation($lockedReservation, $userId);
                } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
                    return ['conflict' => (string) $exception->getMessage(), 'operation' => $operation];
                }
                $nextOperation = $this->newOperation(
                    $lockedReservation,
                    $flightRequest,
                    $userId,
                    $channel,
                    $obligationFingerprint,
                    $amountMinor,
                    $currency,
                    $requestPayload,
                    $operation->generation + 1,
                    $scope,
                );

                $payment = Pago::query()->create([
                    'user_id' => $userId,
                    'reservation_id' => $lockedReservation->id,
                    'flight_request_id' => $flightRequest->id,
                    'payment_type' => 'reservation',
                    'amount' => number_format($amountMinor / 100, 2, '.', ''),
                    'currency' => strtoupper($currency),
                    'provider' => 'stripe',
                    'status' => 'pending',
                    'stripe_mode' => $nextOperation->stripe_mode,
                    'livemode' => $nextOperation->livemode,
                    'gateway_response' => ['charter_operation_id' => $nextOperation->id, 'generation' => $nextOperation->generation],
                ]);
                $nextOperation->forceFill(['payment_id' => $payment->id])->save();
                $nextPayload = $this->attachOperationIdentity($nextOperation, $requestPayload);
                $nextOperation->forceFill(['request_payload' => $nextPayload])->save();

                return ['operation' => $nextOperation->fresh(), 'should_call_stripe' => true];
            } elseif (! $createdNewOperation) {
                return ['conflict' => 'PAYMENT_OPERATION_REQUIRES_RECONCILIATION', 'operation' => $operation];
            }

            $payment = Pago::query()->where('reservation_id', $lockedReservation->id)
                ->where('status', 'pending')->where('provider', 'manual')->whereNull('stripe_payment_intent_id')
                ->whereNull('stripe_checkout_session_id')->whereNull('paid_at')->whereJsonContains('gateway_response->contract_signature_placeholder', true)
                ->lockForUpdate()->latest('id')->first();

            if ($payment && ((int) round((float) $payment->amount * 100) !== $amountMinor
                || strtoupper((string) $payment->currency) !== strtoupper($currency))) {
                $payment = null;
            }

            if ($payment) {
                $payment->forceFill([
                    'provider' => 'stripe',
                    'stripe_mode' => $operation->stripe_mode,
                    'livemode' => $operation->livemode,
                    'transaction_reference' => null,
                    'gateway_response' => [
                        ...((array) $payment->gateway_response),
                        'contract_signature_placeholder' => false,
                        'charter_operation_id' => $operation->id,
                        'generation' => $operation->generation,
                    ],
                ])->save();
            } else {
                $payment = Pago::query()->create([
                    'user_id' => $userId,
                    'reservation_id' => $lockedReservation->id,
                    'flight_request_id' => $flightRequest->id,
                    'payment_type' => 'reservation',
                    'amount' => number_format($amountMinor / 100, 2, '.', ''),
                    'currency' => strtoupper($currency),
                    'provider' => 'stripe',
                    'status' => 'pending',
                    'stripe_mode' => $operation->stripe_mode,
                    'livemode' => $operation->livemode,
                    'gateway_response' => ['charter_operation_id' => $operation->id, 'generation' => $operation->generation],
                ]);
            }
            $operation->forceFill(['payment_id' => $payment->id])->save();
            $requestPayload = $this->attachOperationIdentity($operation, $requestPayload);
            $operation->forceFill(['request_payload' => $requestPayload])->save();

            return ['operation' => $operation->fresh(), 'should_call_stripe' => true];
        }, 3);
    }

    public function complete(CharterPaymentOperation $operation, string $stripeObjectId, array $responsePayload): void
    {
        DB::transaction(function () use ($operation, $stripeObjectId, $responsePayload) {
            $locked = CharterPaymentOperation::query()->whereKey($operation->id)->lockForUpdate()->firstOrFail();
            $payment = Pago::query()->whereKey($locked->payment_id)->lockForUpdate()->firstOrFail();
            $clientSecret = $responsePayload['client_secret'] ?? null;
            unset($responsePayload['client_secret']);
            $field = $locked->channel === 'checkout'
                ? 'stripe_checkout_session_id'
                : 'stripe_payment_intent_id';

            $locked->forceFill([
                'state' => in_array($locked->state, ['succeeded', 'refunded', 'confirmed_not_chargeable'], true)
                    ? $locked->state
                    : 'pending',
                'response_payload' => $responsePayload,
                'client_secret' => $clientSecret,
                $field => $stripeObjectId,
                'last_error' => null,
                'completed_at' => now(),
            ])->save();
            $payment->forceFill([
                $field => $stripeObjectId,
                'transaction_reference' => $stripeObjectId,
                'stripe_mode' => $locked->stripe_mode,
                'livemode' => $locked->livemode,
                'gateway_response' => [
                    ...(array) $payment->gateway_response,
                    ...array_diff_key($responsePayload, array_flip(['client_secret', 'publishable_key'])),
                    'charter_operation_id' => $locked->id,
                    'generation' => $locked->generation,
                ],
            ])->save();
        }, 3);
    }

    public function markUncertain(CharterPaymentOperation $operation, string $error): void
    {
        DB::transaction(function () use ($operation, $error) {
            $locked = CharterPaymentOperation::query()->whereKey($operation->id)->lockForUpdate()->first();
            if (! $locked || in_array($locked->state, ['succeeded', 'refunded', 'confirmed_not_chargeable'], true)) {
                return;
            }
            $locked->forceFill([
                'state' => 'uncertain',
                'last_error' => mb_substr($error, 0, 4000),
                'last_attempt_at' => now(),
            ])->save();
        }, 3);
    }

    public function markConfirmedNotChargeable(CharterPaymentOperation $operation, string $evidence): void
    {
        if (! in_array($evidence, ['checkout_session_expired', 'payment_intent_canceled'], true)) {
            throw new \InvalidArgumentException('The retry evidence is not an allowed non-chargeable Stripe state.');
        }
        if (($operation->channel === 'checkout' && $evidence !== 'checkout_session_expired')
            || ($operation->channel === 'payment_intent' && $evidence !== 'payment_intent_canceled')) {
            throw new \InvalidArgumentException('The retry evidence does not match the Stripe operation channel.');
        }

        DB::transaction(function () use ($operation, $evidence) {
            $locked = CharterPaymentOperation::query()->whereKey($operation->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->state, ['creating', 'uncertain', 'pending'], true)) {
                return;
            }
            $locked->forceFill([
                'state' => 'confirmed_not_chargeable',
                'safe_retry_evidence' => $evidence,
                'last_error' => null,
            ])->save();
            if ($locked->payment_id) {
                Pago::query()->whereKey($locked->payment_id)->where('status', 'pending')->update([
                    'status' => 'cancelled',
                    'failure_reason' => $evidence,
                    'updated_at' => now(),
                ]);
            }
        }, 3);
    }

    public function stripeIdempotencyKey(CharterPaymentOperation $operation): string
    {
        return (string) $operation->stripe_idempotency_key;
    }

    private function newOperation(
        Reserva $reservation,
        SolicitudVuelo $flightRequest,
        int $userId,
        string $channel,
        string $fingerprint,
        int $amountMinor,
        string $currency,
        array $requestPayload,
        int $generation,
        array $scope,
    ): CharterPaymentOperation {
        return CharterPaymentOperation::query()->create([
            'reservation_id' => $reservation->id,
            'flight_request_id' => $flightRequest->id,
            'user_id' => $userId,
            'obligation_fingerprint' => $fingerprint,
            'channel' => $channel,
            'state' => 'creating',
            'generation' => $generation,
            'stripe_idempotency_key' => $this->stripeKey($reservation->id),
            'amount_minor' => $amountMinor,
            'currency' => strtoupper($currency),
            'stripe_mode' => $scope['mode'],
            'livemode' => $scope['livemode'],
            'test_authorization_id' => $scope['authorization_id'],
            'request_payload' => $requestPayload,
            'last_attempt_at' => now(),
        ]);
    }

    private function stripeKey(int $reservationId): string
    {
        return 'charter-reservation-'.$reservationId.'-'.Str::uuid();
    }

    private function attachOperationIdentity(CharterPaymentOperation $operation, array $payload): array
    {
        $identity = [
            'charter_payment_operation_id' => (string) $operation->id,
            'charter_payment_generation' => (string) $operation->generation,
            'charter_obligation_fingerprint' => (string) $operation->obligation_fingerprint,
            'charter_payment_id' => (string) ($operation->payment_id ?? ''),
            'reservation_id' => (string) $operation->reservation_id,
            'flight_request_id' => (string) $operation->flight_request_id,
            'client_id' => (string) $operation->user_id,
            'financial_product' => 'charter_reservation',
            'payment_mode' => (string) $operation->stripe_mode,
            'livemode' => $operation->livemode ? 'true' : 'false',
        ];
        $payload['metadata'] = [...(array) ($payload['metadata'] ?? []), ...$identity];
        if (isset($payload['payment_intent_data']) && is_array($payload['payment_intent_data'])) {
            $payload['payment_intent_data']['metadata'] = [
                ...(array) ($payload['payment_intent_data']['metadata'] ?? []),
                ...$identity,
            ];
        }

        return $payload;
    }
}
