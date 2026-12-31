<?php

namespace App\Servicios\Pagos;

use App\Modelos\CharterPaymentOperation;
use App\Modelos\CharterRefund;
use App\Modelos\Pago;
use App\Modelos\Reserva;
use App\Modelos\SolicitudVuelo;
use App\Servicios\Aeronaves\AircraftAvailabilityService;
use App\Servicios\RedAviation\ProviderFlightNotificationService;
use App\Servicios\Reservas\CommercialSnapshotService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Owns only Charter reservation payment webhook transitions. */
class CharterPaymentWebhookService
{
    private ?string $processingMode = null;
    private ?bool $processingLivemode = null;
    public function handle(
        string $eventType,
        object $object,
        ?string $eventId,
        string $mode = 'live',
        ?bool $eventLivemode = null,
    ): bool
    {
        if (! in_array($mode, ['test', 'live'], true)
            || ($eventLivemode !== null && $eventLivemode !== ($mode === 'live'))) {
            Log::warning('Charter webhook rejected for an invalid Stripe mode.', [
                'event_id' => $eventId,
                'event_type' => $eventType,
                'mode' => in_array($mode, ['test', 'live'], true) ? $mode : 'invalid',
            ]);
            return false;
        }
        $this->processingMode = $mode;
        $this->processingLivemode = $eventLivemode;

        if (! in_array($eventType, [
            'payment_intent.succeeded', 'payment_intent.payment_failed', 'payment_intent.canceled',
            'payment_intent.processing', 'payment_intent.requires_action',
            'checkout.session.completed', 'checkout.session.async_payment_succeeded',
            'checkout.session.async_payment_failed', 'checkout.session.expired', 'charge.refunded',
            'refund.updated', 'refund.failed',
        ], true)) {
            return false;
        }

        $metadata = $this->metadata($object);
        if (($metadata['domain'] ?? null) === 'empty_leg'
            || (isset($metadata['billing_context']) && ! in_array($metadata['billing_context'], ['charter', 'charter_reservation'], true))) {
            return false;
        }
        $isIntent = str_starts_with($eventType, 'payment_intent.');
        $isCharge = $eventType === 'charge.refunded';
        $intentId = $isIntent ? (string) ($object->id ?? '') : (string) ($isCharge
            ? ($object->payment_intent ?? '') : ($object->payment_intent ?? ''));
        $checkoutId = str_starts_with($eventType, 'checkout.session.') ? (string) ($object->id ?? '') : '';
        $operationId = (int) ($metadata['charter_payment_operation_id'] ?? 0);

        $resolved = $this->resolve($intentId, $checkoutId, $operationId, $metadata);
        if (! $resolved && ! $this->hasCharterSignal($metadata, $intentId, $checkoutId)) {
            return false;
        }

        if (! $resolved) {
            [$knownReservation, $knownFlight] = $this->safeMetadataContext($metadata);
            $receivedAmount = max(0, (int) ($object->amount_received ?? $object->amount_total ?? $object->amount ?? 0));
            $receivedCurrency = strtoupper((string) ($object->currency ?? 'USD'));
            $snapshotAmount = $knownReservation
                ? (int) round(((float) data_get($knownReservation->commercial_snapshot, 'total_amount', $knownReservation->total_amount)) * 100)
                : 0;
            $snapshotCurrency = strtoupper((string) data_get($knownReservation?->commercial_snapshot, 'currency', $knownReservation?->currency ?? ''));
            $commercialMismatch = $knownReservation && ($receivedAmount !== $snapshotAmount || $receivedCurrency !== $snapshotCurrency
                || (isset($metadata['client_id']) && (int) $metadata['client_id'] !== (int) $knownFlight?->client_id));
            $this->recordException(
                $intentId ?: 'unresolved:'.($eventId ?: hash('sha256', $eventType.$checkoutId)),
                $knownReservation?->id,
                $knownFlight?->id,
                $receivedAmount,
                $receivedCurrency,
                $commercialMismatch ? 'charter_webhook_amount_or_currency_mismatch' : 'charter_webhook_identity_unresolved',
                ['event_id' => $eventId, 'event_type' => $eventType, 'checkout_session_id' => $checkoutId,
                    'payment_intent_id' => $intentId, 'received_amount_minor' => $receivedAmount,
                    'snapshot_amount_minor' => $snapshotAmount, 'received_currency' => $receivedCurrency,
                    'snapshot_currency' => $snapshotCurrency],
            );
            if ($knownReservation) {
                $this->audit($knownFlight?->client_id, $commercialMismatch ? 'stripe_webhook_commercial_mismatch' : 'stripe_webhook_invalid_metadata',
                    $commercialMismatch ? 'Stripe envio un pago con importe o moneda que no coincide con la reserva Charter.'
                        : 'Stripe envio un pago cuya identidad Charter no pudo verificarse.',
                    ['event_id' => $eventId, 'flight_request_id' => $knownFlight?->id,
                        'reservation_id' => $knownReservation->id, 'payment_intent_id' => $intentId,
                        'received_amount_minor' => $receivedAmount, 'snapshot_amount_minor' => $snapshotAmount,
                        'received_currency' => $receivedCurrency, 'snapshot_currency' => $snapshotCurrency,
                        'result' => 'rejected']);
            }

            return true;
        }

        [$operation, $payment] = $resolved;
        // New Charter events are actionable only when the persisted operation,
        // payment row and signed event all agree. Legacy NULL scope is review-only.
        if (! $operation || ! in_array($operation->stripe_mode, ['test', 'live'], true)
            || $operation->stripe_mode !== $mode || $operation->livemode !== $eventLivemode
            || $payment?->stripe_mode !== $mode || $payment?->livemode !== $eventLivemode
            || ($metadata['payment_mode'] ?? null) !== $mode
            || ($metadata['financial_product'] ?? null) !== 'charter_reservation') {
            $this->recordException($intentId ?: 'unresolved:'.$eventId,
                $operation?->reservation_id ?? $payment?->reservation_id,
                $operation?->flight_request_id ?? $payment?->flight_request_id,
                max(0, (int) ($object->amount_received ?? $object->amount_total ?? $object->amount ?? 0)),
                strtoupper((string) ($object->currency ?? 'USD')),
                'charter_payment_scope_unverified_or_mismatched',
                ['event_id' => $eventId, 'event_type' => $eventType,
                    'payment_intent_id' => $intentId, 'checkout_session_id' => $checkoutId,
                    'stored_mode' => $operation?->stripe_mode, 'event_mode' => $mode,
                    'stored_livemode' => $operation?->livemode, 'event_livemode' => $eventLivemode,
                    'result' => 'review_required'], $mode, $eventLivemode);

            return true;
        }

        try {
            DB::transaction(function () use ($operation, $payment, $eventType, $object, $eventId, $metadata, $intentId, $checkoutId, $mode, $eventLivemode) {
                // Lock order matches A.2 acquisition: reservation, operation, payment, request.
                $reservation = Reserva::query()->whereKey($operation?->reservation_id ?? $payment?->reservation_id)
                    ->lockForUpdate()->first();
                $lockedOperation = $operation
                    ? CharterPaymentOperation::query()->whereKey($operation->id)->lockForUpdate()->first()
                    : null;
                $lockedPayment = $payment
                    ? Pago::query()->whereKey($payment->id)->lockForUpdate()->first()
                    : null;
                $flight = SolicitudVuelo::query()->whereKey($lockedOperation?->flight_request_id ?? $lockedPayment?->flight_request_id)
                    ->lockForUpdate()->first();

                if (! $reservation || ! $flight || ($lockedOperation && (int) $lockedOperation->payment_id !== (int) $lockedPayment?->id)) {
                    $this->recordException($intentId ?: 'unresolved:'.$eventId, $reservation?->id, $flight?->id,
                        max(0, (int) ($object->amount_received ?? $object->amount_total ?? $object->amount ?? 0)),
                        strtoupper((string) ($object->currency ?? 'USD')), 'charter_webhook_relationship_mismatch',
                        ['event_id' => $eventId, 'event_type' => $eventType, 'operation_id' => $lockedOperation?->id,
                            'payment_id' => $lockedPayment?->id]);

                    return;
                }

                if ($lockedOperation?->stripe_mode !== $mode || $lockedOperation?->livemode !== $eventLivemode
                    || $lockedPayment?->stripe_mode !== $mode || $lockedPayment?->livemode !== $eventLivemode) {
                    $this->recordException($intentId ?: 'unresolved:'.$eventId, $reservation->id, $flight->id,
                        max(0, (int) ($object->amount_received ?? $object->amount_total ?? $object->amount ?? 0)),
                        strtoupper((string) ($object->currency ?? 'USD')), 'charter_payment_scope_mismatch',
                        ['event_id' => $eventId, 'event_mode' => $mode, 'event_livemode' => $eventLivemode,
                            'operation_mode' => $lockedOperation?->stripe_mode, 'payment_mode' => $lockedPayment?->stripe_mode]);
                    return;
                }

                if (! $this->metadataMatches($metadata, $lockedOperation, $lockedPayment, $reservation, $flight)
                    || ! $this->externalIdsMatch($lockedOperation, $lockedPayment, $intentId, $checkoutId, $eventType, $metadata)) {
                    $this->recordException($intentId ?: 'unresolved:'.$eventId, $reservation->id, $flight->id,
                        max(0, (int) ($object->amount_received ?? $object->amount_total ?? $object->amount ?? 0)),
                        strtoupper((string) ($object->currency ?? 'USD')), 'charter_webhook_identity_contradiction',
                        ['event_id' => $eventId, 'event_type' => $eventType, 'operation_id' => $lockedOperation?->id,
                            'payment_id' => $lockedPayment?->id, 'checkout_session_id' => $checkoutId,
                            'payment_intent_id' => $intentId, 'metadata' => $this->safeIdentityMetadata($metadata)]);
                    $this->audit($flight->client_id, 'stripe_webhook_invalid_metadata',
                        'Los identificadores de Stripe contradicen la operación y las relaciones guardadas de Charter.',
                        ['event_id' => $eventId, 'reservation_id' => $reservation->id,
                            'flight_request_id' => $flight->id, 'payment_id' => $lockedPayment?->id,
                            'payment_intent_id' => $intentId, 'checkout_session_id' => $checkoutId,
                            'result' => 'rejected']);

                    return;
                }

                if ($eventType === 'payment_intent.succeeded'
                    || $eventType === 'checkout.session.async_payment_succeeded'
                    || ($eventType === 'checkout.session.completed' && ($object->payment_status ?? '') === 'paid')) {
                    $this->settle($lockedOperation, $lockedPayment, $reservation, $flight, $object, $eventType, $eventId, $intentId, $checkoutId);

                    return;
                }

                if ($eventType === 'payment_intent.processing' || $eventType === 'payment_intent.requires_action'
                    || ($eventType === 'checkout.session.completed' && ($object->payment_status ?? '') !== 'paid')) {
                    if ($lockedOperation && ! in_array($lockedOperation->state, ['succeeded', 'refunded'], true)) {
                        $response = (array) ($lockedOperation->response_payload ?? []);
                        $response['last_webhook'] = ['event_id' => $eventId, 'event_type' => $eventType, 'status' => $object->status ?? $object->payment_status ?? null];
                        $lockedOperation->forceFill(['state' => in_array($lockedOperation->state, ['creating', 'uncertain'], true)
                            ? $lockedOperation->state : 'pending', 'response_payload' => $response])->save();
                    }
                    if ($lockedPayment && ! in_array($lockedPayment->status, ['paid', 'refunded'], true)) {
                        $payload = (array) ($lockedPayment->gateway_response ?? []);
                        $payload['last_webhook'] = ['event_id' => $eventId, 'event_type' => $eventType];
                        $lockedPayment->forceFill(['gateway_response' => $payload])->save();
                    }

                    return;
                }

                if ($eventType === 'payment_intent.payment_failed' || $eventType === 'checkout.session.async_payment_failed') {
                    // A failed attempt is not proof that the underlying object cannot charge.
                    if ($lockedPayment && in_array($lockedPayment->status, ['paid', 'refunded'], true)) {
                        $this->audit($lockedPayment->user_id, 'stripe_webhook_out_of_order_ignored',
                            'Stripe envio un evento tardio que no pudo revertir un pago ya confirmado.',
                            ['event_id' => $eventId, 'event_type' => $eventType, 'payment_id' => $lockedPayment->id,
                                'reservation_id' => $reservation->id, 'result' => 'ignored']);
                    } elseif ($lockedPayment) {
                        $lockedPayment->forceFill(['failure_reason' => mb_substr((string) ($object->last_payment_error->message ?? 'Stripe payment attempt failed.'), 0, 500)])->save();
                    }
                    return;
                }

                if ($eventType === 'payment_intent.canceled' || $eventType === 'checkout.session.expired') {
                    if ($lockedOperation && $lockedOperation->state !== 'succeeded'
                        && ! ($lockedPayment && $lockedPayment->status === 'paid')) {
                        app(CharterPaymentOperationService::class)->markConfirmedNotChargeable(
                            $lockedOperation,
                            $eventType === 'checkout.session.expired' ? 'checkout_session_expired' : 'payment_intent_canceled',
                        );
                    }
                    return;
                }

                if ($eventType === 'charge.refunded') {
                    $this->applyRefund($lockedOperation, $lockedPayment, $reservation, $flight, $object, $eventId, $mode);
                    return;
                }

                if (in_array($eventType, ['refund.updated', 'refund.failed'], true)) {
                    $matched = $this->applyRefundEvent($lockedPayment, $object, $eventId, $mode);
                    if (! $matched) {
                        $this->recordException($intentId ?: 'unresolved:'.$eventId, $reservation->id, $flight->id,
                            max(0, (int) ($object->amount ?? 0)), strtoupper((string) ($object->currency ?? $lockedPayment->currency)),
                            'charter_refund_event_requires_charge_reconciliation', ['event_id' => $eventId,
                                'event_type' => $eventType, 'refund_id' => (string) ($object->id ?? ''),
                                'refund_status' => (string) ($object->status ?? '')]);
                        $this->audit($lockedPayment->user_id, 'stripe_webhook_refund_requires_review',
                            'Stripe reporto un reembolso Charter que no pudo vincularse con una solicitud administrativa local.',
                            ['event_id' => $eventId, 'reservation_id' => $reservation->id,
                                'flight_request_id' => $flight->id, 'payment_id' => $lockedPayment->id,
                                'refund_id' => (string) ($object->id ?? ''), 'result' => 'review_required']);
                    }
                }
            }, 3);
        } catch (Throwable $exception) {
            // Re-throw so the event ledger marks this delivery retryable.
            throw $exception;
        }

        return true;
    }

    private function settle(?CharterPaymentOperation $operation, ?Pago $payment, Reserva $reservation,
        SolicitudVuelo $flight, object $object, string $eventType, ?string $eventId, string $intentId, string $checkoutId): void
    {
        $isCheckout = str_starts_with($eventType, 'checkout.session.');
        $actualMinor = $isCheckout ? (int) ($object->amount_total ?? 0)
            : (int) ($object->amount_received ?? 0);
        $currency = strtoupper((string) ($object->currency ?? ''));
        $expectedMinor = $operation?->amount_minor ?? (int) round((float) ($payment?->amount ?? 0) * 100);
        $expectedCurrency = strtoupper((string) ($operation?->currency ?? $payment?->currency ?? ''));
        try {
            if ($reservation->commercial_snapshot) {
                app(CommercialSnapshotService::class)->assertIntegrity($reservation);
            }
        } catch (Throwable $e) {
            $this->recordException($intentId ?: 'unresolved:'.$eventId, $reservation->id, $flight->id, $actualMinor,
                $currency ?: 'USD', 'charter_commercial_snapshot_invalid', ['event_id' => $eventId, 'message' => $e->getMessage()]);
            return;
        }
        $snapshotMinor = (int) round(((float) data_get($reservation->commercial_snapshot, 'total_amount', $reservation->total_amount)) * 100);
        $snapshotCurrency = strtoupper((string) data_get($reservation->commercial_snapshot, 'currency', $reservation->currency));
        $remotePaid = $isCheckout
            ? ($object->payment_status ?? '') === 'paid'
            : (($object->status ?? '') === 'succeeded' && isset($object->amount_received) && ($actualMinor > 0));
        if (! $remotePaid || $actualMinor <= 0 || $actualMinor !== $expectedMinor || $actualMinor !== $snapshotMinor
            || $currency !== $expectedCurrency || $currency !== $snapshotCurrency) {
            $this->recordException($intentId ?: 'unresolved:'.$eventId, $reservation->id, $flight->id, $actualMinor,
                $currency ?: 'USD', 'charter_webhook_amount_or_currency_mismatch', ['event_id' => $eventId,
                    'event_type' => $eventType, 'expected_minor' => $expectedMinor, 'snapshot_minor' => $snapshotMinor,
                    'expected_currency' => $expectedCurrency, 'snapshot_currency' => $snapshotCurrency,
                    'checkout_session_id' => $checkoutId, 'payment_intent_id' => $intentId]);
            $this->audit($flight->client_id, 'stripe_webhook_commercial_mismatch',
                'Stripe envio un cobro Charter que no coincide con el importe autorizado o la moneda.',
                ['event_id' => $eventId, 'event_type' => $eventType, 'flight_request_id' => $flight->id,
                    'reservation_id' => $reservation->id, 'expected_amount_minor' => $expectedMinor,
                    'received_amount_minor' => $actualMinor, 'expected_currency' => $expectedCurrency,
                    'received_currency' => $currency, 'result' => 'rejected']);
            return;
        }

        if ($payment && strtolower((string) $payment->status) === 'refunded') {
            $this->recordException($intentId ?: 'unresolved:'.$eventId, $reservation->id, $flight->id,
                $actualMinor, $currency, 'charter_success_event_after_refund', ['event_id' => $eventId,
                    'event_type' => $eventType, 'payment_id' => $payment->id,
                    'refund_evidence' => data_get($payment->gateway_response, 'stripe_refund_evidence'),
                    'result' => 'refund_state_preserved']);
            $this->audit($payment->user_id, 'stripe_webhook_out_of_order_ignored',
                'Stripe envio una confirmación de pago posterior a evidencia de reembolso; se conservó el estado reembolsado.',
                ['event_id' => $eventId, 'reservation_id' => $reservation->id, 'flight_request_id' => $flight->id,
                    'payment_id' => $payment->id, 'payment_intent_id' => $intentId,
                    'result' => 'refund_state_preserved']);
            return;
        }

        if (! $payment) {
            // Historical compatibility is allowed only with an exact ID already stored
            // on the request and one unambiguous reservation.
            $reservations = Reserva::query()->where('flight_request_id', $flight->id)->get();
            if ($reservations->count() !== 1 || ! in_array($intentId, array_filter([
                $flight->stripe_payment_intent_id,
            ]), true)) {
                $this->recordException($intentId ?: 'unresolved:'.$eventId, $reservation->id, $flight->id,
                    $actualMinor, $currency, 'charter_webhook_payment_row_missing', ['event_id' => $eventId]);
                return;
            }
            $payment = Pago::query()->create(['user_id' => $flight->client_id, 'reservation_id' => $reservation->id,
                'flight_request_id' => $flight->id, 'payment_type' => 'reservation', 'amount' => $actualMinor / 100,
                'currency' => $currency, 'provider' => 'stripe', 'status' => 'pending']);
        }

        if ($operation?->stripe_mode === 'test') {
            $testResult = [
                'event_id' => $eventId,
                'event_type' => $eventType,
                'payment_intent_id' => $intentId,
                'checkout_session_id' => $checkoutId,
                'amount_received_minor' => $actualMinor,
                'currency' => $currency,
                'payment_mode' => 'test',
                'livemode' => false,
                'result' => 'simulated_success',
                'commercial_settlement' => false,
            ];
            $gateway = (array) ($payment->gateway_response ?? []);
            $gateway['stripe_test_result'] = $testResult;
            $payment->forceFill([
                'status' => 'pending',
                'stripe_payment_intent_id' => $intentId ?: $payment->stripe_payment_intent_id,
                'stripe_checkout_session_id' => $checkoutId ?: $payment->stripe_checkout_session_id,
                'paid_at' => null,
                'transaction_reference' => null,
                'failure_reason' => 'Stripe TEST simulation succeeded; no commercial settlement was applied.',
                'gateway_response' => $gateway,
            ])->save();
            $response = (array) ($operation->response_payload ?? []);
            $response['test_result'] = $testResult;
            $operation->forceFill([
                'state' => 'succeeded', 'response_payload' => $response,
                'stripe_payment_intent_id' => $intentId ?: $operation->stripe_payment_intent_id,
                'stripe_checkout_session_id' => $checkoutId ?: $operation->stripe_checkout_session_id,
                'completed_at' => $operation->completed_at ?? now(), 'last_error' => null,
            ])->save();
            $this->audit($flight->client_id, 'charter_test_payment_simulated',
                'Stripe TEST confirmó la simulación; no se liquidó ni modificó la reservación comercial.', [
                    'event_id' => $eventId, 'flight_request_id' => $flight->id,
                    'reservation_id' => $reservation->id, 'payment_id' => $payment->id,
                    'operation_id' => $operation->id, 'amount_minor' => $actualMinor,
                    'currency' => $currency, 'result' => 'simulated_without_commercial_settlement',
                ]);

            return;
        }

        $gateway = (array) ($payment->gateway_response ?? []);
        $gateway['stripe_settlement'] = ['event_id' => $eventId, 'event_type' => $eventType,
            'payment_intent_id' => $intentId, 'checkout_session_id' => $checkoutId,
            'amount_received_minor' => $actualMinor, 'currency' => $currency,
            'financial_product' => 'charter_reservation', 'payment_mode' => $operation?->stripe_mode,
            'livemode' => $operation?->livemode];
        $payment->forceFill(['status' => 'paid', 'amount' => number_format($actualMinor / 100, 2, '.', ''),
            'currency' => $currency, 'transaction_reference' => $intentId ?: $checkoutId,
            'stripe_payment_intent_id' => $intentId ?: $payment->stripe_payment_intent_id,
            'stripe_checkout_session_id' => $checkoutId ?: $payment->stripe_checkout_session_id,
            'paid_at' => $payment->paid_at ?? now(), 'failure_reason' => null, 'gateway_response' => $gateway])->save();
        if ($operation && $operation->state !== 'refunded') {
            $response = (array) ($operation->response_payload ?? []);
            $response['settlement'] = $gateway['stripe_settlement'];
            $operation->forceFill(['state' => 'succeeded', 'response_payload' => $response,
                'stripe_payment_intent_id' => $intentId ?: $operation->stripe_payment_intent_id,
                'stripe_checkout_session_id' => $checkoutId ?: $operation->stripe_checkout_session_id,
                'completed_at' => $operation->completed_at ?? now(), 'last_error' => null])->save();
        }

        // A late, genuine Stripe settlement must remain visible when a manual
        // receipt was already recorded. Preserve both receipts and stop the flow
        // in reconciliation instead of silently replacing either payment.
        $manualReceipt = \App\Modelos\CharterManualPaymentReceipt::query()->where('reservation_id', $reservation->id)
            ->whereIn('status', ['confirmed', 'review_required'])
            ->where(function ($query) use ($payment) {
                $query->whereNull('payment_id')->orWhere('payment_id', '!=', $payment->id);
            })->orderBy('id')->lockForUpdate()->first();
        $separateManualPayment = Pago::query()->where('reservation_id', $reservation->id)
            ->where('status', 'paid')->where('provider', 'manual')
            ->where('id', '!=', $payment->id)->orderBy('id')->lockForUpdate()->first();
        if ($manualReceipt || $separateManualPayment) {
            $doubleReceiptExceptionId = 'unresolved:manual-stripe:'.substr(hash('sha256', (string) ($eventId ?: $intentId)), 0, 32);
            $this->recordException($doubleReceiptExceptionId, $reservation->id, $flight->id,
                $actualMinor, $currency, 'charter_manual_and_stripe_payments_both_received', [
                    'event_id' => $eventId, 'stripe_payment_id' => $payment->id,
                    'manual_payment_id' => $separateManualPayment?->id, 'manual_receipt_id' => $manualReceipt?->id,
                    'result' => 'both_payments_preserved_for_reconciliation',
                ]);
            $reservation->update(['status' => 'payment_review_required']);
            $flight->update(['payment_status' => 'paid', 'status' => 'payment_review_required', 'workflow_status' => 'payment_review_required']);
            $this->audit($flight->client_id, 'charter_manual_stripe_duplicate_received',
                'Se conservaron un pago manual y un pago Stripe reales para conciliación.', [
                    'event_id' => $eventId, 'reservation_id' => $reservation->id, 'flight_request_id' => $flight->id,
                    'manual_payment_id' => $separateManualPayment?->id, 'manual_receipt_id' => $manualReceipt?->id,
                    'stripe_payment_id' => $payment->id,
                    'result' => 'review_required',
                ]);
            return;
        }

        $cancelled = in_array(strtolower((string) $reservation->status), ['cancelled', 'canceled', 'expired'], true)
            || in_array(strtolower((string) $flight->status), ['cancelled', 'canceled', 'expired'], true);
        if ($cancelled) {
            $this->recordException($intentId ?: 'unresolved:'.$eventId, $reservation->id, $flight->id, $actualMinor,
                $currency, 'charter_payment_received_after_cancellation', ['event_id' => $eventId,
                    'event_type' => $eventType, 'result' => 'recorded_without_reactivation']);
            $this->audit($flight->client_id, 'stripe_webhook_payment_received_after_cancellation',
                'Stripe confirmo un pago después de cancelar o expirar; se conservó la evidencia sin reactivar la operación.',
                ['event_id' => $eventId, 'flight_request_id' => $flight->id, 'reservation_id' => $reservation->id,
                    'payment_intent_id' => $intentId, 'checkout_session_id' => $checkoutId,
                    'amount_received_minor' => $actualMinor, 'result' => 'recorded_without_reactivation']);
            return;
        }

        if ($reservation->is_test) {
            $flight->update(['payment_method' => $isCheckout ? 'stripe_checkout' : 'card', 'payment_status' => 'paid',
                'stripe_checkout_session_id' => $checkoutId ?: $flight->stripe_checkout_session_id,
                'stripe_payment_intent_id' => $intentId ?: $flight->stripe_payment_intent_id,
                'workflow_status' => 'pago confirmado', 'status' => 'reserved']);
            $reservation->update(['status' => 'paid']);
            $this->audit($flight->client_id, 'charter_test_webhook_payment_confirmed',
                'Se confirmó un pago de prueba Charter aislado de inventario y notificaciones comerciales.',
                ['event_id' => $eventId, 'event_type' => $eventType, 'flight_request_id' => $flight->id,
                    'reservation_id' => $reservation->id, 'payment_id' => $payment->id,
                    'payment_intent_id' => $intentId, 'amount_received_minor' => $actualMinor,
                    'currency' => $currency, 'result' => 'test_applied']);
            return;
        }

        try {
            app(AircraftAvailabilityService::class)->blockAircraftForPaidReservation($reservation->fresh(['flightRequest.legs', 'legs']));
        } catch (Throwable $exception) {
            $reservation->update(['status' => 'payment_review_required']);
            $flight->update(['payment_status' => 'paid', 'status' => 'payment_review_required',
                'workflow_status' => 'payment_review_required']);
            $this->recordException($intentId ?: 'unresolved:'.$eventId, $reservation->id, $flight->id, $actualMinor,
                $currency, 'aircraft_availability_conflict_after_external_payment', ['event_id' => $eventId,
                    'message' => mb_substr($exception->getMessage(), 0, 500)]);
            return;
        }
        $flight->update(['payment_method' => $isCheckout ? 'stripe_checkout' : 'card', 'payment_status' => 'paid',
            'stripe_checkout_session_id' => $checkoutId ?: $flight->stripe_checkout_session_id,
            'stripe_payment_intent_id' => $intentId ?: $flight->stripe_payment_intent_id,
            'workflow_status' => 'pago confirmado', 'status' => 'payment_confirmed']);
        $reservation->update(['status' => 'paid']);
        app(ProviderFlightNotificationService::class)->updateConfirmedPayment($flight->fresh(), [
            'payment_method' => $isCheckout ? 'stripe_checkout' : 'card', 'payment_status' => 'paid',
            'stripe_checkout_session_id' => $checkoutId ?: $flight->stripe_checkout_session_id,
            'stripe_payment_intent_id' => $intentId ?: $flight->stripe_payment_intent_id,
            'workflow_status' => 'pago confirmado', 'status' => 'payment_confirmed'], $reservation);
        $this->audit($flight->client_id, 'stripe_webhook_payment_confirmed',
            'Stripe confirmo el pago de una reserva Charter.',
            ['event_id' => $eventId, 'event_type' => $eventType, 'flight_request_id' => $flight->id,
                'reservation_id' => $reservation->id, 'payment_id' => $payment->id,
                'payment_intent_id' => $intentId, 'checkout_session_id' => $checkoutId,
                'amount_received_minor' => $actualMinor, 'currency' => $currency, 'result' => 'applied']);
    }

    private function applyRefund(?CharterPaymentOperation $operation, ?Pago $payment, Reserva $reservation,
        SolicitudVuelo $flight, object $charge, ?string $eventId, string $mode): void
    {
        if (! $payment) {
            return;
        }
        $amount = (int) ($charge->amount ?? 0);
        $refunded = (int) ($charge->amount_refunded ?? 0);
        $currency = strtoupper((string) ($charge->currency ?? ''));
        $expectedAmount = (int) round(((float) $payment->amount) * 100);
        $expectedCurrency = strtoupper((string) $payment->currency);
        if ($amount <= 0 || $refunded <= 0 || $refunded > $amount
            || $amount !== $expectedAmount || $currency !== $expectedCurrency) {
            $this->recordException((string) ($charge->payment_intent ?? $payment->stripe_payment_intent_id ?? 'unresolved:'.$eventId),
                $reservation->id, $flight->id, max(0, $refunded), $currency ?: $expectedCurrency,
                'charter_refund_amount_or_currency_mismatch', ['event_id' => $eventId,
                    'charge_amount_minor' => $amount, 'expected_amount_minor' => $expectedAmount,
                    'amount_refunded_minor' => $refunded, 'charge_currency' => $currency,
                    'expected_currency' => $expectedCurrency, 'result' => 'payment_state_preserved']);
            $this->audit($payment->user_id, 'stripe_webhook_refund_mismatch',
                'Stripe reporto un reembolso Charter que no coincide con la transaccion original.',
                ['event_id' => $eventId, 'reservation_id' => $reservation->id,
                    'flight_request_id' => $flight->id, 'payment_id' => $payment->id,
                    'charge_amount_minor' => $amount, 'expected_amount_minor' => $expectedAmount,
                    'amount_refunded_minor' => $refunded, 'currency' => $currency,
                    'result' => 'review_required']);
            return;
        }
        if ($operation?->stripe_mode === 'test') {
            $gateway = (array) ($payment->gateway_response ?? []);
            $gateway['stripe_test_refund_result'] = [
                'event_id' => $eventId,
                'amount_refunded_minor' => $refunded,
                'currency' => $currency,
                'result' => $refunded >= $amount ? 'simulated_refund' : 'simulated_partial_refund',
                'commercial_settlement' => false,
            ];
            $payment->forceFill(['gateway_response' => $gateway])->save();
            $this->audit($payment->user_id, 'charter_test_refund_simulated',
                'Stripe TEST registró un reembolso simulado sin modificar la reservación comercial.', [
                    'event_id' => $eventId, 'reservation_id' => $reservation->id,
                    'flight_request_id' => $flight->id, 'payment_id' => $payment->id,
                    'amount_refunded_minor' => $refunded, 'result' => 'simulated_without_commercial_settlement',
                ]);

            return;
        }
        $full = $amount > 0 && $refunded >= $amount;
        $stripeRefunds = data_get($charge, 'refunds.data', []);
        foreach (is_array($stripeRefunds) ? $stripeRefunds : [] as $stripeRefund) {
            $this->applyRefundEvent($payment, $stripeRefund, $eventId, $mode);
        }
        $gateway = (array) ($payment->gateway_response ?? []);
        $previousRefundEvidence = (array) ($gateway['stripe_refund_evidence'] ?? []);
        $eventIds = array_values(array_unique(array_filter([
            ...((array) ($previousRefundEvidence['event_ids'] ?? [])), $eventId,
        ])));
        $previousRefunded = (int) ($previousRefundEvidence['amount_minor'] ?? 0);
        if ($refunded < $previousRefunded) {
            // Stripe can deliver an older cumulative charge snapshot after a newer
            // refund event. Keep the highest observed cumulative amount terminal.
            $gateway['stripe_refund_evidence'] = [...$previousRefundEvidence,
                'event_ids' => $eventIds, 'last_out_of_order_event_id' => $eventId,
                'result' => 'older_refund_snapshot_ignored'];
            $payment->forceFill(['gateway_response' => $gateway])->save();
            $this->audit($payment->user_id, 'stripe_webhook_out_of_order_refund_ignored',
                'Stripe envio un estado acumulado de reembolso anterior al ya registrado.',
                ['event_id' => $eventId, 'reservation_id' => $reservation->id,
                    'flight_request_id' => $flight->id, 'payment_id' => $payment->id,
                    'observed_refund_minor' => $refunded, 'recorded_refund_minor' => $previousRefunded,
                    'result' => 'preserved_highest_refund']);
            return;
        }
        $gateway['stripe_refund_evidence'] = ['event_id' => $eventId, 'event_ids' => $eventIds, 'amount_minor' => $refunded,
            'original_amount_minor' => $amount, 'status' => $full ? 'refunded' : 'partial_refund_review'];
        // payments.status is a legacy enum without partial-refund values. Keep the
        // paid identity intact for a partial refund and persist the exception evidence.
        $payment->forceFill(['status' => $full ? 'refunded' : 'paid', 'gateway_response' => $gateway,
            'failure_reason' => $full ? 'Pago reembolsado en Stripe.' : 'Reembolso parcial requiere conciliacion.'])->save();
        if ($operation) {
            $response = (array) ($operation->response_payload ?? []);
            $response['refund'] = $gateway['stripe_refund_evidence'];
            if ($full) {
                $operation->forceFill(['state' => 'refunded', 'response_payload' => $response])->save();
            } else {
                $operation->forceFill(['response_payload' => $response])->save();
            }
        }
        if ($reservation->is_test) {
            $reservation->update(['status' => 'pending_payment']);
            $flight->update(['payment_status' => 'refunded', 'workflow_status' => 'pago pendiente',
                'status' => 'reserved']);
            $this->audit($payment->user_id, 'charter_test_webhook_refund_confirmed',
                'Se confirmó un reembolso Charter TEST sin liberar inventario comercial.',
                ['event_id' => $eventId, 'reservation_id' => $reservation->id, 'flight_request_id' => $flight->id,
                    'payment_id' => $payment->id, 'amount_refunded_minor' => $refunded, 'result' => 'test_applied']);
            return;
        }
        if (! $full) {
            $this->recordException((string) ($charge->payment_intent ?? 'unresolved:'.$eventId), $payment->reservation_id,
                $payment->flight_request_id, $refunded, strtoupper((string) ($charge->currency ?? 'USD')),
                'charter_partial_refund_requires_review', ['event_id' => $eventId, 'original_amount_minor' => $amount]);
            $this->audit($payment->user_id, 'stripe_webhook_partial_refund_ignored',
                'Stripe reporto un reembolso parcial Charter; se conserva el estado operativo y se bloquean nuevos cobros para revisión.',
                ['event_id' => $eventId, 'reservation_id' => $reservation->id, 'flight_request_id' => $flight->id,
                    'payment_id' => $payment->id, 'amount_refunded_minor' => $refunded,
                    'original_amount_minor' => $amount, 'result' => 'review_required']);
            return;
        }

        $otherPaid = Pago::query()->where('reservation_id', $reservation->id)->where('status', 'paid')
            ->where('id', '<>', $payment->id)->exists();
        if ($otherPaid) {
            $this->recordException((string) ($charge->payment_intent ?? 'unresolved:'.$eventId), $reservation->id,
                $flight->id, $refunded, strtoupper((string) ($charge->currency ?? 'USD')),
                'charter_refund_conflicts_with_other_paid_transaction', ['event_id' => $eventId, 'payment_id' => $payment->id]);
            return;
        }
        if (! in_array(strtolower((string) $reservation->status), ['cancelled', 'canceled', 'completed'], true)) {
            $reservation->update(['status' => 'pending_payment']);
        }
        if (! in_array(strtolower((string) $flight->status), ['cancelled', 'canceled', 'expired', 'completed'], true)) {
            $flight->update(['payment_status' => 'refunded', 'workflow_status' => 'pago pendiente', 'status' => 'reserved']);
        }
        app(AircraftAvailabilityService::class)->releaseReservationBlock($reservation->fresh(['flightRequest', 'latestPayment']));
        $this->audit($payment->user_id, 'stripe_webhook_payment_refunded',
            'Stripe confirmo el reembolso total de un pago Charter y libero su bloqueo de disponibilidad.',
            ['event_id' => $eventId, 'reservation_id' => $reservation->id, 'flight_request_id' => $flight->id,
                'payment_id' => $payment->id, 'payment_intent_id' => (string) $payment->stripe_payment_intent_id,
                'amount_refunded_minor' => $refunded, 'result' => 'applied']);
    }

    private function applyRefundEvent(Pago $payment, object $stripeRefund, ?string $eventId, string $mode): bool
    {
        $id = (string) ($stripeRefund->id ?? '');
        $metadata = $this->metadata($stripeRefund);
        $localId = (int) ($metadata['charter_refund_id'] ?? 0);
        $refund = $localId > 0 ? CharterRefund::query()->whereKey($localId)->first()
            : ($id !== '' ? CharterRefund::query()->where('stripe_refund_id', $id)->first() : null);
        if (! $refund || $refund->provider !== 'stripe' || (int) $refund->payment_id !== (int) $payment->id
            || $refund->stripe_mode !== $mode || $refund->livemode !== ($mode === 'live')
            || $payment->stripe_mode !== $mode || $payment->livemode !== ($mode === 'live')
            || ($metadata['payment_mode'] ?? null) !== $mode
            || ($metadata['financial_product'] ?? null) !== 'charter_reservation') return false;
        $amount = (int) ($stripeRefund->amount ?? 0);
        $currency = strtoupper((string) ($stripeRefund->currency ?? ''));
        if ($id === '' || $amount !== (int) $refund->amount_minor || $currency !== strtoupper((string) $refund->currency)) {
            $this->recordException((string) ($payment->stripe_payment_intent_id ?: 'unresolved:'.$eventId),
                $refund->reservation_id, $payment->flight_request_id, max(0, $amount), $currency ?: $refund->currency,
                'charter_refund_event_mismatch', ['event_id' => $eventId, 'refund_id' => $id,
                    'charter_refund_id' => $refund->id, 'expected_amount_minor' => $refund->amount_minor,
                    'received_amount_minor' => $amount, 'expected_currency' => $refund->currency, 'received_currency' => $currency]);
            return false;
        }
        $stripeStatus = (string) ($stripeRefund->status ?? '');
        $status = match ($stripeStatus) {
            'succeeded' => 'succeeded', 'failed', 'canceled' => 'failed', default => 'processing',
        };
        $refund->forceFill(['stripe_refund_id' => $id, 'status' => $status,
            'provider_evidence' => ['provider' => 'stripe', 'status' => $stripeStatus,
                'amount' => $amount, 'currency' => $currency, 'event_id' => $eventId,
                'failure_reason' => $stripeRefund->failure_reason ?? null],
            'confirmed_at' => $status === 'succeeded' ? now() : null])->save();
        return true;
    }

    private function resolve(string $intentId, string $checkoutId, int $operationId, array $metadata): ?array
    {
        $operation = null;
        if ($operationId > 0) {
            $operation = CharterPaymentOperation::query()->find($operationId);
        }
        if (! $operation && $intentId !== '') {
            $operation = CharterPaymentOperation::query()->where('stripe_payment_intent_id', $intentId)->first();
        }
        if (! $operation && $checkoutId !== '') {
            $operation = CharterPaymentOperation::query()->where('stripe_checkout_session_id', $checkoutId)->first();
        }
        if ($operation) {
            return [$operation, $operation->payment];
        }

        if ($intentId === '' && $checkoutId === '') {
            return null;
        }
        $payments = Pago::query()->where('provider', 'stripe')->where('payment_type', 'reservation')
            ->where(function ($query) use ($intentId, $checkoutId) {
                if ($intentId !== '') $query->where('stripe_payment_intent_id', $intentId);
                if ($checkoutId !== '') {
                    if ($intentId !== '') $query->orWhere('stripe_checkout_session_id', $checkoutId);
                    else $query->where('stripe_checkout_session_id', $checkoutId);
                }
            })->limit(3)->get();
        if ($payments->count() !== 1) {
            return null;
        }
        $payment = $payments->first();
        $operation = CharterPaymentOperation::query()->where('payment_id', $payment->id)->first();
        return [$operation, $payment];
    }

    private function metadataMatches(array $metadata, ?CharterPaymentOperation $operation, Pago $payment,
        Reserva $reservation, SolicitudVuelo $flight): bool
    {
        foreach (['charter_payment_operation_id', 'charter_payment_generation', 'charter_obligation_fingerprint'] as $operationKey) {
            if (isset($metadata[$operationKey]) && ! $operation) return false;
        }
        $checks = [
            'charter_payment_operation_id' => $operation?->id,
            'charter_payment_generation' => $operation?->generation,
            'charter_obligation_fingerprint' => $operation?->obligation_fingerprint,
            'charter_payment_id' => $operation?->payment_id ?? $payment->id,
            'reservation_id' => $reservation->id,
            'flight_request_id' => $flight->id,
            'client_id' => $flight->client_id,
            'financial_product' => 'charter_reservation',
            'payment_mode' => $operation?->stripe_mode,
            'livemode' => $operation?->livemode ? 'true' : 'false',
        ];
        foreach ($checks as $key => $expected) {
            if (! array_key_exists($key, $metadata) || $expected === null
                || (string) $metadata[$key] !== (string) $expected) {
                return false;
            }
        }
        return (int) $payment->reservation_id === (int) $reservation->id
            && (int) $payment->flight_request_id === (int) $flight->id
            && (int) $reservation->flight_request_id === (int) $flight->id;
    }

    private function externalIdsMatch(?CharterPaymentOperation $operation, Pago $payment,
        string $intentId, string $checkoutId, string $eventType, array $metadata): bool
    {
        if ($intentId !== '') {
            $knownIntent = (string) ($operation?->stripe_payment_intent_id ?: $payment->stripe_payment_intent_id);
            if ($knownIntent !== '' && $knownIntent !== $intentId) return false;
            $intentMayArriveBeforeCreateResponse = in_array($operation?->state, ['creating', 'uncertain', 'pending'], true);
            $checkoutIdentifiesHistoricalPayment = $operation === null && $checkoutId !== ''
                && str_starts_with($eventType, 'checkout.session.')
                && (string) $payment->stripe_checkout_session_id === $checkoutId;
            if ($knownIntent === '' && ! $intentMayArriveBeforeCreateResponse && ! $checkoutIdentifiesHistoricalPayment) return false;
        }
        if ($checkoutId !== '') {
            $knownCheckout = (string) ($operation?->stripe_checkout_session_id ?: $payment->stripe_checkout_session_id);
            if ($knownCheckout !== '' && $knownCheckout !== $checkoutId) return false;
            if ($knownCheckout === '' && ! in_array($operation?->state, ['creating', 'uncertain', 'pending'], true)) return false;
        }
        if ($operation && str_starts_with($eventType, 'checkout.session.') && $operation->channel !== 'checkout') return false;
        if ($operation && str_starts_with($eventType, 'payment_intent.') && $operation->channel !== 'payment_intent'
            && (int) ($metadata['charter_payment_operation_id'] ?? 0) !== (int) $operation->id) {
            // Checkout-created PaymentIntents are permitted when they carry the operation metadata.
            return false;
        }
        return true;
    }

    private function hasCharterSignal(array $metadata, string $intentId, string $checkoutId): bool
    {
        return in_array(($metadata['billing_context'] ?? null), ['charter', 'charter_reservation'], true)
            || isset($metadata['charter_payment_operation_id']) || isset($metadata['charter_obligation_fingerprint'])
            || isset($metadata['reservation_id'])
            || (isset($metadata['flight_request_id']) && ($intentId !== '' || $checkoutId !== ''));
    }

    /** Metadata can locate context only after both persisted relations agree. */
    private function safeMetadataContext(array $metadata): array
    {
        $flightId = (int) ($metadata['flight_request_id'] ?? 0);
        $reservationId = (int) ($metadata['reservation_id'] ?? 0);
        $reservation = $reservationId > 0 ? Reserva::query()->find($reservationId) : null;
        if ($flightId <= 0 && $reservation) $flightId = (int) $reservation->flight_request_id;
        if ($flightId <= 0) return [null, null];
        $flight = SolicitudVuelo::query()->find($flightId);
        if (! $reservation) {
            $reservations = Reserva::query()->where('flight_request_id', $flightId)->limit(2)->get();
            $reservation = $reservations->count() === 1 ? $reservations->first() : null;
        }
        if (! $flight || ! $reservation || (int) $reservation->flight_request_id !== $flight->id
            || ($reservationId > 0 && (int) $reservation->id !== $reservationId)) {
            return [null, null];
        }
        return [$reservation, $flight];
    }

    private function metadata(object $object): array
    {
        $value = $object->metadata ?? [];
        if (is_array($value)) return $value;
        return json_decode(json_encode($value), true) ?: [];
    }

    private function safeIdentityMetadata(array $metadata): array
    {
        $allowed = ['domain', 'billing_context', 'charter_payment_operation_id', 'charter_payment_generation',
            'charter_obligation_fingerprint', 'charter_payment_id', 'reservation_id', 'flight_request_id', 'client_id'];
        return array_intersect_key($metadata, array_flip($allowed));
    }

    private function recordException(string $stripeId, ?int $reservationId, ?int $flightId, int $amountMinor,
        string $currency, string $code, array $details, ?string $mode = null, ?bool $livemode = null): void
    {
        $stripeId = mb_substr($stripeId, 0, 255);
        $mode ??= $this->processingMode;
        $livemode ??= $this->processingLivemode;
        $existing = DB::table('charter_payment_exceptions')->where('stripe_payment_intent_id', $stripeId)->first();
        if ($existing && $mode !== null && ($existing->stripe_mode === null
            || $existing->stripe_mode !== $mode || (bool) $existing->livemode !== $livemode)) {
            $stripeId = 'unresolved:scope:'.substr(hash('sha256', $mode.'|'.$stripeId), 0, 36);
        }
        $row = ['reservation_id' => $reservationId, 'flight_request_id' => $flightId,
            'amount_minor' => max(0, $amountMinor), 'currency' => substr(strtoupper($currency ?: 'USD'), 0, 3),
            'stripe_mode' => $mode, 'livemode' => $livemode,
            'status' => 'open', 'code' => $code, 'details' => json_encode($details, JSON_INVALID_UTF8_SUBSTITUTE),
            'updated_at' => now(), 'created_at' => now()];

        // INSERT ... ON CONFLICT DO NOTHING makes first creation atomic across workers. A
        // follow-up update is limited to open records, so a resolved exception is immutable.
        DB::table('charter_payment_exceptions')->insertOrIgnore([
            'stripe_payment_intent_id' => $stripeId,
            ...$row,
        ]);
        $persisted = DB::table('charter_payment_exceptions')->where('stripe_payment_intent_id', $stripeId)->first();

        // A different mode can win the first insert between the read and insert. Keep its
        // evidence intact and write this event to a deterministic, mode-scoped review key.
        if ($persisted && $mode !== null && ($persisted->stripe_mode !== $mode
            || (bool) $persisted->livemode !== $livemode)) {
            $stripeId = 'unresolved:scope:'.substr(hash('sha256', $mode.'|'.$stripeId), 0, 36);
            DB::table('charter_payment_exceptions')->insertOrIgnore([
                'stripe_payment_intent_id' => $stripeId,
                ...$row,
            ]);
        } else {
            DB::table('charter_payment_exceptions')->where('stripe_payment_intent_id', $stripeId)
                ->where('status', 'open')->update([
                    'reservation_id' => $reservationId,
                    'flight_request_id' => $flightId,
                    'amount_minor' => max(0, $amountMinor),
                    'currency' => substr(strtoupper($currency ?: 'USD'), 0, 3),
                    'stripe_mode' => $mode,
                    'livemode' => $livemode,
                    'code' => $code,
                    'details' => $row['details'],
                    'updated_at' => now(),
                ]);
        }
        Log::warning('Charter Stripe webhook requires financial review.', ['stripe_reference' => $stripeId, 'code' => $code]);
    }

    private function audit(?int $userId, string $action, string $description, array $values): void
    {
        app(\App\Servicios\Administracion\AdminAuditServicio::class)->record(
            actor: $userId ? \App\Modelos\Usuario::query()->find($userId) : null,
            action: $action,
            module: 'reservation_payments',
            entity: 'charter_payment_webhook',
            entityId: $values['reservation_id'] ?? $values['payment_id'] ?? null,
            after: $values,
            result: (string) ($values['result'] ?? 'applied'),
            description: $description,
        );
    }
}
