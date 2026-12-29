<?php

namespace App\Servicios\EmptyLegs;

use App\Enumeraciones\EmptyLegBookingStatus as BookingStatus;
use App\Enumeraciones\EmptyLegFinancialStatus as FinancialStatus;
use App\Enumeraciones\EmptyLegPaymentAttemptStatus as AttemptStatus;
use App\Enumeraciones\EmptyLegPaymentPurpose as Purpose;
use App\Jobs\EmptyLegs\ProcessEmptyLegRefund;
use App\Jobs\EmptyLegs\GenerateEligibleEmptyLegContract;
use App\Modelos\EmptyLeg;
use App\Modelos\EmptyLegBooking;
use App\Modelos\EmptyLegFinancialException;
use App\Modelos\EmptyLegPaymentAttempt;
use App\Modelos\EmptyLegPaymentReconciliation;
use App\Modelos\EmptyLegRefund;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EmptyLegPaymentWebhookService
{
    public function __construct(
        private readonly EmptyLegAircraftProtection $protection,
        private readonly EmptyLegService $legs,
        private readonly EmptyLegEventOutbox $events,
        private readonly EmptyLegContractSignatureVerifier $contractSignatureVerifier,
    ) {}

    public function applyIntent(
        object $intent,
        string $eventType,
        ?string $eventId,
        int $eventCreated,
        string $source,
        ?string $payloadHash = null,
        ?bool $eventLivemode = null,
    ): void {
        $intentId = trim((string) ($intent->id ?? ''));
        $metadata = $this->metadata($intent->metadata ?? []);
        $attemptUuid = trim((string) ($metadata['payment_attempt_id'] ?? ''));
        $candidate = $attemptUuid !== ''
            ? EmptyLegPaymentAttempt::query()->where('uuid', $attemptUuid)->first()
            : null;
        $candidate ??= $intentId !== ''
            ? EmptyLegPaymentAttempt::query()->where('stripe_payment_intent_id', $intentId)->first()
            : null;

        if (! $candidate) {
            $this->recordUnmatched($intent, $eventType, $eventId, $source, $payloadHash);

            return;
        }

        $bookingId = (int) $candidate->booking_id;
        $legId = (int) $candidate->booking()->with('publication')->firstOrFail()->publication->empty_leg_id;
        $refundId = null;
        $contractBookingId = null;

        DB::transaction(function () use ($intent, $intentId, $metadata, $candidate, $bookingId, $legId, $eventType, $eventId, $eventCreated, $source, $payloadHash, $eventLivemode, &$refundId, &$contractBookingId) {
            if ($eventId && EmptyLegPaymentReconciliation::query()->where('stripe_event_id', $eventId)->exists()) {
                return;
            }

            $leg = EmptyLeg::query()->lockForUpdate()->findOrFail($legId);
            $this->protection->lockAircraft($leg);
            $booking = EmptyLegBooking::query()->lockForUpdate()->findOrFail($bookingId);
            $attempt = EmptyLegPaymentAttempt::query()->whereKey($candidate->id)->lockForUpdate()->firstOrFail();
            $objectId = $intentId ?: null;

            $expectedMode = (bool) $booking->is_test ? 'test' : 'live';
            $hasIntentMode = isset($intent->livemode);
            $incomingLivemode = $eventLivemode ?? ($hasIntentMode ? (bool) $intent->livemode : ($expectedMode === 'live'));
            if ((string) $attempt->financial_scope !== $expectedMode || (string) $attempt->stripe_mode !== $expectedMode
                || (bool) $attempt->livemode !== ($expectedMode === 'live') || $incomingLivemode !== ($expectedMode === 'live')
                || ($hasIntentMode && (bool) $intent->livemode !== ($expectedMode === 'live'))) {
                $this->exception($booking, $attempt, 'invalid_payment', 'stripe_mode_scope_mismatch', $intent, $intentId);
                $this->reconciliation($attempt, $eventId, $eventType, $objectId, $source, 'review_required', 'stripe_mode_scope_mismatch', $payloadHash);
                return;
            }

            if ($attempt->status === AttemptStatus::Succeeded) {
                $this->reconciliation($attempt, $eventId, $eventType, $objectId, $source, 'processed', 'already_succeeded', $payloadHash);

                return;
            }

            $expectedMetadata = ($metadata['domain'] ?? null) === 'empty_leg'
                && (string) ($metadata['booking_id'] ?? '') === (string) $booking->id
                && (string) ($metadata['payment_attempt_id'] ?? '') === (string) $attempt->uuid
                && (string) ($metadata['purpose'] ?? '') === $attempt->purpose->value
                && (string) ($metadata['payment_mode'] ?? '') === $expectedMode
                && (string) ($metadata['financial_scope'] ?? '') === $expectedMode;
            $storedIntentMatches = ! $attempt->stripe_payment_intent_id || hash_equals((string) $attempt->stripe_payment_intent_id, $intentId);
            if (! $expectedMetadata || ! $storedIntentMatches || $intentId === '') {
                $this->exception($booking, $attempt, 'invalid_payment', 'stripe_reference_mismatch', $intent, $intentId);
                $this->reconciliation($attempt, $eventId, $eventType, $objectId, $source, 'review_required', 'stripe_reference_mismatch', $payloadHash);

                return;
            }

            $remoteStatus = (string) ($intent->status ?? '');
            $stripeCreated = max(0, (int) ($intent->created ?? $eventCreated));
            $incomingTime = CarbonImmutable::createFromTimestampUTC($eventCreated > 0 ? $eventCreated : $stripeCreated);
            $lastEvent = $attempt->last_stripe_event_created_at;
            $succeededEvent = $eventType === 'payment_intent.succeeded' || $remoteStatus === 'succeeded';
            if (! $succeededEvent && $lastEvent && $incomingTime->lessThan($lastEvent)) {
                $this->reconciliation($attempt, $eventId, $eventType, $objectId, $source, 'ignored', 'older_stripe_event', $payloadHash);

                return;
            }

            $attempt->stripe_payment_intent_id = $intentId;
            $attempt->stripe_status = $remoteStatus !== '' ? $remoteStatus : $this->statusFromEvent($eventType);
            $attempt->livemode = $incomingLivemode;
            $attempt->stripe_created_at ??= CarbonImmutable::createFromTimestampUTC($stripeCreated);
            $attempt->last_stripe_event_created_at = $incomingTime;

            if ($succeededEvent) {
                $received = max(0, (int) ($intent->amount_received ?? 0));
                $receivedCurrency = strtoupper((string) ($intent->currency ?? ''));
                $attempt->amount_received_minor = $received;
                $attempt->amount_received_currency = $receivedCurrency !== '' ? $receivedCurrency : null;
                $attempt->status = AttemptStatus::Succeeded;
                $attempt->paid_at = now('UTC');
                $attempt->failure_code = null;
                $attempt->save();

                $sameCurrency = $receivedCurrency === strtoupper((string) $booking->currency);
                $expectedAmountMatches = (int) ($intent->amount ?? 0) === (int) $attempt->amount_requested_minor
                    && $received === (int) $attempt->amount_requested_minor;
                if (! $sameCurrency || ! $expectedAmountMatches) {
                    $code = ! $sameCurrency ? 'currency_mismatch' : 'amount_mismatch';
                    $this->exception($booking, $attempt, 'invalid_payment', $code, $intent, $intentId);
                    if ($sameCurrency) {
                        $booking->paid_minor = (int) $booking->paid_minor + $received;
                    }
                    $booking->financial_status = FinancialStatus::ReviewRequired;
                    $booking->save();
                    if ($received > 0) {
                        $refundId = $this->scheduleRefund($booking, $attempt, $received, $receivedCurrency ?: (string) $booking->currency, 'invalid_payment');
                    }
                    $this->reconciliation($attempt, $eventId, $eventType, $intentId, $source, 'review_required', $code, $payloadHash);

                    return;
                }

                if ($attempt->purpose === Purpose::Balance && ! $this->contractSignatureVerifier->isVerified($booking)) {
                    $booking->paid_minor = (int) $booking->paid_minor + $received;
                    $booking->financial_status = FinancialStatus::ReviewRequired;
                    $booking->save();
                    $this->exception($booking, $attempt, 'invalid_payment', 'contract_signature_required', $intent, $intentId);
                    $this->reconciliation($attempt, $eventId, $eventType, $intentId, $source, 'review_required', 'contract_signature_required', $payloadHash);

                    return;
                }

                $reservationValid = $this->bookingCanBeSettled($booking, $leg, $attempt, $incomingTime);
                if (! $reservationValid) {
                    $booking->paid_minor = (int) $booking->paid_minor + $received;
                    $booking->financial_status = FinancialStatus::RefundPending;
                    $booking->save();
                    $this->exception($booking, $attempt, 'late_payment', 'booking_no_longer_payable', $intent, $intentId);
                    $refundId = $this->scheduleRefund($booking, $attempt, $received, $receivedCurrency, 'late_payment');
                    $this->reconciliation($attempt, $eventId, $eventType, $intentId, $source, 'review_required', 'late_payment_refund_scheduled', $payloadHash);

                    return;
                }

                $booking->paid_minor = (int) $booking->paid_minor + $received;
                $outstanding = max(0, (int) $booking->total_minor - (int) $booking->paid_minor);
                if ($attempt->purpose !== Purpose::Balance) {
                    if ($booking->status !== BookingStatus::Held) {
                        $booking->financial_status = FinancialStatus::ReviewRequired;
                        $booking->save();
                        $this->exception($booking, $attempt, 'invalid_payment', 'booking_state_changed', $intent, $intentId);
                        $refundId = $this->scheduleRefund($booking, $attempt, $received, $receivedCurrency, 'invalid_payment');
                        $this->reconciliation($attempt, $eventId, $eventType, $intentId, $source, 'review_required', 'booking_state_changed', $payloadHash);

                        return;
                    }
                    $booking->status = BookingStatus::Confirmed;
                    $booking->balance_due_at = $outstanding > 0
                        ? $this->balanceDeadline($booking, $incomingTime)
                        : null;
                    $booking->save();
                    $this->protection->synchronize($leg, $incomingTime);
                }
                $booking->financial_status = $outstanding === 0 ? FinancialStatus::Paid : FinancialStatus::PartiallyPaid;
                $booking->save();
                $this->events->record('empty_legs.payment.verified', 'booking', (int) $booking->id,
                    'payment-verified:'.$attempt->id, ['booking_id' => (int) $booking->id, 'publication_id' => (int) $booking->publication_id]);
                if ($attempt->purpose !== Purpose::Balance) {
                    $this->events->record('empty_legs.booking.confirmed', 'booking', (int) $booking->id,
                        'booking-confirmed:'.$booking->id, ['booking_id' => (int) $booking->id, 'publication_id' => (int) $booking->publication_id]);
                }
                if ($outstanding === 0) {
                    $this->events->record('empty_legs.booking.balance_settled', 'booking', (int) $booking->id,
                        'booking-balance-settled:'.$booking->id, ['booking_id' => (int) $booking->id, 'publication_id' => (int) $booking->publication_id]);
                }
                $contractBookingId = (int) $booking->id;
                $this->reconciliation($attempt, $eventId, $eventType, $intentId, $source, 'processed', 'payment_verified', $payloadHash);

                return;
            }

            $attempt->status = match (true) {
                $eventType === 'payment_intent.canceled', $remoteStatus === 'canceled' => AttemptStatus::Cancelled,
                $eventType === 'payment_intent.processing', $remoteStatus === 'processing' => AttemptStatus::Processing,
                $eventType === 'payment_intent.requires_action', $remoteStatus === 'requires_action', $remoteStatus === 'requires_payment_method' => AttemptStatus::RequiresAction,
                $eventType === 'payment_intent.payment_failed' => AttemptStatus::RequiresAction,
                default => AttemptStatus::Pending,
            };
            $failureCode = data_get($intent, 'last_payment_error.code');
            $attempt->failure_code = $failureCode ? Str::limit((string) $failureCode, 80, '') : null;
            $attempt->save();
            if ($attempt->status === AttemptStatus::Cancelled || $attempt->status === AttemptStatus::RequiresAction) {
                $booking->financial_status = (int) $booking->paid_minor > 0 ? FinancialStatus::PartiallyPaid : FinancialStatus::Unpaid;
            } else {
                $booking->financial_status = FinancialStatus::Processing;
            }
            $booking->save();
            $this->reconciliation($attempt, $eventId, $eventType, $intentId, $source, 'processed', 'payment_status_updated', $payloadHash);
        }, 3);

        if ($refundId) {
            ProcessEmptyLegRefund::dispatch($refundId)->afterCommit();
        }
        if ($contractBookingId !== null) {
            GenerateEligibleEmptyLegContract::dispatch($contractBookingId, (string) ($eventId ?: $intentId))
                ->onConnection('database')->onQueue('empty-legs-contracts')->afterCommit();
        }
    }

    public function applyRefund(object $refund, ?string $eventId, string $eventType, string $source, ?string $payloadHash = null, ?bool $eventLivemode = null): void
    {
        $refundId = trim((string) ($refund->id ?? ''));
        $metadata = $this->metadata($refund->metadata ?? []);
        $local = $refundId !== '' ? EmptyLegRefund::query()->where('stripe_refund_id', $refundId)->first() : null;
        $local ??= ! empty($metadata['empty_leg_refund_id'])
            ? EmptyLegRefund::query()->where('uuid', (string) $metadata['empty_leg_refund_id'])->first()
            : null;
        if (! $local) {
            $paymentIntentId = trim((string) ($refund->payment_intent ?? ''));
            $attempt = $paymentIntentId !== ''
                ? EmptyLegPaymentAttempt::query()->where('stripe_payment_intent_id', $paymentIntentId)->first()
                : null;
            if ($attempt) {
                $booking = $attempt->booking;
                $expectedMode = (bool) $booking?->is_test ? 'test' : 'live';
                if (! $booking || (string) $attempt->financial_scope !== $expectedMode || (string) $attempt->stripe_mode !== $expectedMode
                    || ($eventLivemode !== null && $eventLivemode !== ($expectedMode === 'live'))) {
                    EmptyLegPaymentReconciliation::query()->firstOrCreate(['stripe_event_id' => $eventId], [
                        'payment_attempt_id' => $attempt->id, 'stripe_event_type' => $eventType, 'stripe_object_id' => $refundId ?: null,
                        'source' => $source, 'status' => 'review_required', 'outcome_code' => 'stripe_mode_scope_mismatch',
                        'payload_sha256' => $payloadHash, 'processed_at' => now('UTC'),
                    ]);
                    return;
                }
            }
            EmptyLegPaymentReconciliation::query()->firstOrCreate(['stripe_event_id' => $eventId], [
                'payment_attempt_id' => $attempt?->id,
                'stripe_event_type' => $eventType, 'stripe_object_id' => $refundId ?: null,
                'source' => $source, 'status' => 'review_required', 'outcome_code' => 'unmatched_refund',
                'payload_sha256' => $payloadHash, 'processed_at' => now('UTC'),
            ]);
            if ($attempt) {
                EmptyLegFinancialException::query()->updateOrCreate(
                    ['payment_attempt_id' => $attempt->id, 'exception_type' => 'unmatched_refund'],
                    ['booking_id' => $attempt->booking_id, 'stripe_payment_intent_id' => $paymentIntentId,
                        'status' => 'open', 'amount_minor' => max(0, (int) ($refund->amount ?? 0)),
                        'currency' => strtoupper((string) ($refund->currency ?? '')) ?: null,
                        'code' => 'stripe_refund_did_not_match_local_obligation',
                        'details' => ['stripe_refund_id' => $refundId ?: null, 'event_type' => $eventType]],
                );
                EmptyLegBooking::query()->whereKey($attempt->booking_id)
                    ->update(['financial_status' => FinancialStatus::ReviewRequired->value]);
            }

            return;
        }

        $local->load('booking', 'attempt');
        $expectedMode = (bool) $local->booking->is_test ? 'test' : 'live';
        $remoteLivemode = isset($refund->livemode) ? (bool) $refund->livemode : $eventLivemode;
        if ((string) $local->attempt->financial_scope !== $expectedMode || (string) $local->attempt->stripe_mode !== $expectedMode
            || (bool) $local->attempt->livemode !== ($expectedMode === 'live')
            || ($remoteLivemode !== null && $remoteLivemode !== ($expectedMode === 'live'))) {
            EmptyLegPaymentReconciliation::query()->firstOrCreate(['stripe_event_id' => $eventId], [
                'payment_attempt_id' => $local->payment_attempt_id, 'stripe_event_type' => $eventType,
                'stripe_object_id' => $refundId ?: null, 'source' => $source, 'status' => 'review_required',
                'outcome_code' => 'stripe_mode_scope_mismatch', 'payload_sha256' => $payloadHash, 'processed_at' => now('UTC'),
            ]);
            return;
        }
        $remotePaymentIntentId = trim((string) ($refund->payment_intent ?? ''));
        $remoteAttemptUuid = trim((string) ($metadata['payment_attempt_id'] ?? ''));
        $remoteBookingId = trim((string) ($metadata['booking_id'] ?? ''));
        $referenceMismatch = ($remotePaymentIntentId !== '' && $remotePaymentIntentId !== (string) $local->attempt->stripe_payment_intent_id)
            || $remoteAttemptUuid !== (string) $local->attempt->uuid
            || $remoteBookingId !== (string) $local->booking_id
            || (string) ($metadata['domain'] ?? '') !== 'empty_leg'
            || (string) ($metadata['empty_leg_refund_id'] ?? '') !== (string) $local->uuid
            || (string) ($metadata['payment_mode'] ?? '') !== $expectedMode
            || (string) ($metadata['financial_scope'] ?? '') !== $expectedMode;
        if ($referenceMismatch) {
            EmptyLegPaymentReconciliation::query()->firstOrCreate(['stripe_event_id' => $eventId], [
                'payment_attempt_id' => $local->payment_attempt_id, 'stripe_event_type' => $eventType,
                'stripe_object_id' => $refundId ?: null, 'source' => $source, 'status' => 'review_required',
                'outcome_code' => 'refund_reference_mismatch', 'payload_sha256' => $payloadHash, 'processed_at' => now('UTC'),
            ]);
            EmptyLegFinancialException::query()->updateOrCreate(
                ['payment_attempt_id' => $local->payment_attempt_id, 'exception_type' => 'refund_reference_mismatch'],
                ['booking_id' => $local->booking_id, 'stripe_payment_intent_id' => $local->attempt->stripe_payment_intent_id,
                    'status' => 'open', 'amount_minor' => max(0, (int) ($refund->amount ?? 0)),
                    'currency' => strtoupper((string) ($refund->currency ?? '')) ?: null,
                    'code' => 'stripe_refund_reference_does_not_match_local_attempt',
                    'details' => ['stripe_refund_id' => $refundId ?: null, 'stripe_payment_intent_id' => $remotePaymentIntentId ?: null]],
            );
            EmptyLegBooking::query()->whereKey($local->booking_id)->update(['financial_status' => FinancialStatus::ReviewRequired->value]);

            return;
        }
        $bookingId = (int) $local->booking_id;
        $legId = (int) $local->booking->publication()->value('empty_leg_id');
        DB::transaction(function () use ($local, $bookingId, $legId, $refund, $refundId, $eventId, $eventType, $source, $payloadHash) {
            if ($eventId && EmptyLegPaymentReconciliation::query()->where('stripe_event_id', $eventId)->exists()) {
                return;
            }
            $leg = EmptyLeg::query()->lockForUpdate()->findOrFail($legId);
            $this->protection->lockAircraft($leg);
            $booking = EmptyLegBooking::query()->lockForUpdate()->findOrFail($bookingId);
            $attempt = EmptyLegPaymentAttempt::query()->whereKey($local->payment_attempt_id)->lockForUpdate()->firstOrFail();
            $refundRow = EmptyLegRefund::query()->whereKey($local->id)->lockForUpdate()->firstOrFail();
            $status = (string) ($refund->status ?? '');
            $alreadySucceeded = $refundRow->status->value === 'succeeded';
            if ($alreadySucceeded && $status !== 'succeeded') {
                $this->reconciliation($refundRow->attempt, $eventId, $eventType, $refundId ?: null, $source,
                    'ignored', 'refund_terminal_success_preserved', $payloadHash);

                return;
            }

            $requestedAmount = (int) $refundRow->amount_minor;
            $receivedAmount = isset($refund->amount) && (int) $refund->amount > 0
                ? (int) $refund->amount
                : $requestedAmount;
            $receivedCurrency = strtoupper((string) ($refund->currency ?? $refundRow->currency));
            $otherSucceeded = (int) $attempt->refunds()->where('id', '!=', $refundRow->id)->where('status', 'succeeded')->sum('amount_minor');
            $otherObligations = (int) $attempt->refunds()->where('id', '!=', $refundRow->id)
                ->whereIn('status', ['pending', 'processing', 'failed'])->sum('amount_minor');
            $refundMismatch = $receivedAmount > $requestedAmount
                || $otherSucceeded + $otherObligations + $receivedAmount > (int) $attempt->amount_received_minor
                || $receivedCurrency !== strtoupper((string) $refundRow->currency);
            if ($refundMismatch) {
                $this->events->record('empty_legs.refund.review_required', 'booking', (int) $booking->id,
                    'refund-review:'.$refundRow->id,
                    ['booking_id' => (int) $booking->id, 'publication_id' => (int) $booking->publication_id]);
            }
            $refundRow->stripe_refund_id ??= $refundId ?: null;
            if ($receivedAmount > 0 && $receivedAmount <= (int) $booking->paid_minor && $receivedCurrency === strtoupper((string) $booking->currency)) {
                $refundRow->amount_minor = $receivedAmount;
            }
            $refundRow->status = in_array($status, ['succeeded', 'failed', 'pending'], true) ? $status : 'processing';
            $refundRow->failure_code = data_get($refund, 'failure_reason');
            $refundRow->next_retry_at = $refundRow->status->value === 'failed'
                ? now('UTC')->addMinutes(min(1440, 2 ** min(10, (int) $refundRow->retry_count)))
                : null;
            if ($refundRow->status->value === 'succeeded') {
                $refundRow->refunded_at = now('UTC');
            }
            $refundRow->save();

            if ($refundRow->status->value === 'succeeded') {
                if (! $alreadySucceeded) {
                    $this->events->record('empty_legs.refund.completed', 'booking', (int) $booking->id,
                        'refund-completed:'.$refundRow->id, ['booking_id' => (int) $booking->id, 'publication_id' => (int) $booking->publication_id]);
                }
                if (! $alreadySucceeded && $refundRow->currency === $booking->currency) {
                    $booking->refunded_minor = min((int) $booking->paid_minor,
                        (int) $booking->refunded_minor + (int) $refundRow->amount_minor);
                }
                if ($refundMismatch) {
                    EmptyLegFinancialException::query()->updateOrCreate(
                        ['payment_attempt_id' => $refundRow->payment_attempt_id, 'exception_type' => 'refund_mismatch'],
                        [
                            'booking_id' => $booking->id,
                            'stripe_payment_intent_id' => $refundRow->attempt->stripe_payment_intent_id,
                            'status' => 'open',
                            'amount_minor' => $receivedAmount,
                            'currency' => in_array($receivedCurrency, ['MXN', 'USD'], true) ? $receivedCurrency : null,
                            'code' => 'stripe_refund_amount_or_currency_mismatch',
                            'details' => ['requested_amount_minor' => $requestedAmount, 'received_currency' => $receivedCurrency],
                        ],
                    );
                    $booking->financial_status = FinancialStatus::ReviewRequired;
                } else {
                    $remainingRefund = $booking->paymentAttempts()->whereHas('refunds', fn ($query) => $query->whereIn('status', ['pending', 'processing', 'failed']))->exists();
                    $booking->financial_status = $remainingRefund
                        ? FinancialStatus::RefundPending
                        : ((int) $booking->refunded_minor >= (int) $booking->paid_minor ? FinancialStatus::Refunded : FinancialStatus::PartiallyRefunded);
                }
                $booking->save();
            } else {
                $booking->financial_status = FinancialStatus::RefundPending;
                $booking->save();
            }

            app(EmptyLegCancellationService::class)->finalizeRefund($refundRow, $booking, $leg);

            $this->reconciliation($refundRow->attempt, $eventId, $eventType, $refundId ?: null, $source,
                $refundRow->status->value === 'succeeded' ? 'processed' : 'review_required', 'refund_'.$refundRow->status->value, $payloadHash);
        }, 3);
    }

    public function applyChargeRefunded(object $charge, ?string $eventId, string $eventType, ?string $payloadHash = null, ?bool $eventLivemode = null): bool
    {
        $paymentIntentId = trim((string) ($charge->payment_intent ?? ''));
        if ($paymentIntentId === '') {
            return false;
        }
        $attempt = EmptyLegPaymentAttempt::query()->where('stripe_payment_intent_id', $paymentIntentId)->first();
        if (! $attempt) {
            return false;
        }

        $remoteRefunds = data_get($charge, 'refunds.data', []);
        if (! is_array($remoteRefunds) || $remoteRefunds === []) {
            EmptyLegFinancialException::query()->updateOrCreate(
                ['payment_attempt_id' => $attempt->id, 'exception_type' => 'unmatched_refund'],
                ['booking_id' => $attempt->booking_id, 'stripe_payment_intent_id' => $paymentIntentId,
                    'status' => 'open', 'amount_minor' => max(0, (int) ($charge->amount_refunded ?? 0)),
                    'currency' => strtoupper((string) ($charge->currency ?? $attempt->currency)),
                    'code' => 'charge_refunded_without_refund_objects'],
            );
            EmptyLegBooking::query()->whereKey($attempt->booking_id)
                ->update(['financial_status' => FinancialStatus::ReviewRequired->value]);

            return true;
        }
        foreach ($remoteRefunds as $index => $refund) {
            if (! is_object($refund)) {
                continue;
            }
            $refund->payment_intent = $paymentIntentId;
            $this->applyRefund($refund, $index === 0 ? $eventId : null, $eventType, 'webhook', $payloadHash, $eventLivemode);
        }

        return true;
    }

    private function bookingCanBeSettled(EmptyLegBooking $booking, EmptyLeg $leg, EmptyLegPaymentAttempt $attempt, CarbonImmutable $now): bool
    {
        if ($attempt->purpose === Purpose::Balance) {
            return $booking->status === BookingStatus::Confirmed
                && in_array($booking->financial_status, [FinancialStatus::PartiallyPaid, FinancialStatus::Processing], true)
                && $booking->balance_due_at?->isAfter($now)
                && $leg->departure_at->isAfter($now)
                && (int) $attempt->amount_requested_minor === max(0, (int) $booking->total_minor - (int) $booking->paid_minor);
        }

        if ($booking->status !== BookingStatus::Held || ! $booking->expires_at->isAfter($now)
            || $booking->publication->status->value !== 'published'
            || ! $this->protection->ready()
            || ! $this->legs->isVisible($leg)) {
            return false;
        }

        $completePassengers = $booking->passengers()->whereRaw("trim(full_name) <> ''")->count();
        if ($completePassengers !== (int) $booking->quantity) {
            return false;
        }

        $block = $leg->protection()->lockForUpdate()->first();
        if (! $block) {
            return false;
        }
        // The aircraft block is shared per Empty Leg. Once one booking is confirmed it
        // stays booked while other still-valid seat holds on the same publication settle.
        if ($block->status === 'held') {
            if (! $block->hold_expires_at) {
                return false;
            }
            $blockExpiry = CarbonImmutable::parse($block->hold_expires_at, config('app.timezone'))->utc();
            if (! $blockExpiry->isAfter($now)) {
                return false;
            }
        } elseif ($block->status !== 'booked'
            || ! $booking->publication->bookings()->where('status', BookingStatus::Confirmed->value)->exists()) {
            return false;
        }

        return match ($attempt->purpose) {
            Purpose::Deposit => (int) $booking->deposit_percent > 0
                && (int) $attempt->amount_requested_minor === (int) $booking->deposit_minor
                && (int) $booking->paid_minor === 0,
            Purpose::Full => (int) $attempt->amount_requested_minor === (int) $booking->total_minor
                && (int) $booking->paid_minor === 0,
            default => false,
        };
    }

    private function balanceDeadline(EmptyLegBooking $booking, CarbonImmutable $now): CarbonImmutable
    {
        $days = (int) config('empty_legs.balance_due_days');

        return min($now->addDays($days), $booking->publication->emptyLeg->departure_at);
    }

    private function exception(EmptyLegBooking $booking, EmptyLegPaymentAttempt $attempt, string $type, string $code, object $intent, string $intentId): void
    {
        EmptyLegFinancialException::query()->updateOrCreate(
            ['payment_attempt_id' => $attempt->id, 'exception_type' => $type],
            [
                'booking_id' => $booking->id,
                'stripe_payment_intent_id' => $intentId ?: null,
                'status' => 'open',
                'amount_minor' => isset($intent->amount_received) ? max(0, (int) $intent->amount_received) : null,
                'currency' => isset($intent->currency) ? strtoupper((string) $intent->currency) : null,
                'code' => $code,
                'details' => ['stripe_status' => (string) ($intent->status ?? ''), 'livemode' => (bool) ($intent->livemode ?? false)],
            ],
        );
        $this->events->record('empty_legs.financial.exception', 'booking', (int) $booking->id,
            'financial-exception:'.$attempt->id.':'.$type,
            ['booking_id' => (int) $booking->id, 'publication_id' => (int) $booking->publication_id]);
    }

    private function scheduleRefund(EmptyLegBooking $booking, EmptyLegPaymentAttempt $attempt, int $amount, string $currency, string $reason): ?int
    {
        if ($amount < 1 || ! $attempt->stripe_payment_intent_id) {
            return null;
        }
        $refund = EmptyLegRefund::query()->firstOrCreate(
            ['payment_attempt_id' => $attempt->id, 'reason' => $reason],
            [
                'uuid' => (string) Str::uuid(), 'booking_id' => $booking->id,
                'amount_minor' => $amount, 'currency' => strtoupper($currency), 'status' => 'pending',
                'stripe_idempotency_key' => 'empty-leg-refund:'.Str::uuid(), 'requested_at' => now('UTC'),
            ],
        );
        $booking->financial_status = FinancialStatus::RefundPending;
        $booking->save();
        if ($refund->wasRecentlyCreated) {
            $this->events->record('empty_legs.refund.requested', 'booking', (int) $booking->id,
                'refund-requested:'.$refund->id, ['booking_id' => (int) $booking->id, 'publication_id' => (int) $booking->publication_id]);
        }

        return (int) $refund->id;
    }

    private function reconciliation(EmptyLegPaymentAttempt $attempt, ?string $eventId, string $eventType, ?string $objectId, string $source, string $status, string $code, ?string $hash): void
    {
        if ($eventId && EmptyLegPaymentReconciliation::query()->where('stripe_event_id', $eventId)->exists()) {
            return;
        }
        EmptyLegPaymentReconciliation::query()->create([
            'payment_attempt_id' => $attempt->id,
            'stripe_event_id' => $eventId,
            'stripe_event_type' => Str::limit($eventType, 100, ''),
            'stripe_object_id' => $objectId,
            'source' => $source,
            'status' => $status,
            'outcome_code' => $code,
            'payload_sha256' => $hash,
            'processed_at' => now('UTC'),
        ]);
    }

    private function recordUnmatched(object $intent, string $eventType, ?string $eventId, string $source, ?string $payloadHash): void
    {
        $intentId = (string) ($intent->id ?? '');
        if ($eventId && EmptyLegPaymentReconciliation::query()->where('stripe_event_id', $eventId)->exists()) {
            return;
        }
        DB::transaction(function () use ($intentId, $eventType, $eventId, $source, $payloadHash) {
            EmptyLegPaymentReconciliation::query()->create([
                'stripe_event_id' => $eventId,
                'stripe_event_type' => Str::limit($eventType, 100, ''),
                'stripe_object_id' => $intentId ?: null,
                'source' => $source,
                'status' => 'review_required',
                'outcome_code' => 'unmatched_payment_intent',
                'payload_sha256' => $payloadHash,
                'processed_at' => now('UTC'),
            ]);
        });
    }

    private function metadata(mixed $metadata): array
    {
        if (is_array($metadata)) {
            return $metadata;
        }
        if (is_object($metadata) && method_exists($metadata, 'toArray')) {
            return $metadata->toArray();
        }

        return is_object($metadata) ? get_object_vars($metadata) : [];
    }

    private function statusFromEvent(string $eventType): string
    {
        return match ($eventType) {
            'payment_intent.succeeded' => 'succeeded',
            'payment_intent.payment_failed' => 'requires_payment_method',
            'payment_intent.canceled' => 'canceled',
            'payment_intent.processing' => 'processing',
            default => 'pending',
        };
    }
}
