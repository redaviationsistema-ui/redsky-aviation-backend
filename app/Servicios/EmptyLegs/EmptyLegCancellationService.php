<?php

namespace App\Servicios\EmptyLegs;

use App\Enumeraciones\EmptyLegBookingStatus as BookingStatus;
use App\Enumeraciones\EmptyLegPaymentAttemptStatus as AttemptStatus;
use App\Enumeraciones\EmptyLegPaymentPurpose as Purpose;
use App\Modelos\EmptyLeg;
use App\Modelos\EmptyLegBooking;
use App\Modelos\EmptyLegCancellationCase;
use App\Modelos\EmptyLegContract;
use App\Modelos\EmptyLegContractEvent;
use App\Modelos\EmptyLegPaymentAttempt;
use App\Modelos\EmptyLegRefund;
use App\Modelos\EmptyLegRefundPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class EmptyLegCancellationService
{
    public function __construct(
        private readonly EmptyLegEventOutbox $events,
        private readonly EmptyLegAircraftProtection $protection,
        private readonly EmptyLegRefundService $refunds,
    ) {}

    public function request(int $clientId, int $bookingId, string $reason, string $idempotencyKey): EmptyLegCancellationCase
    {
        $candidate = EmptyLegBooking::query()->with('publication')->where('client_id', $clientId)->findOrFail($bookingId);
        $legId = (int) $candidate->publication->empty_leg_id;
        $hash = hash('sha256', $idempotencyKey);

        $case = DB::transaction(function () use ($clientId, $bookingId, $reason, $hash, $legId): EmptyLegCancellationCase {
            $leg = EmptyLeg::query()->lockForUpdate()->findOrFail($legId);
            $this->protection->lockAircraft($leg);
            $booking = EmptyLegBooking::query()->with(['contract.documents', 'publication'])->lockForUpdate()->findOrFail($bookingId);
            abort_unless((int) $booking->client_id === $clientId, 404);
            abort_unless($booking->status === BookingStatus::Confirmed, 409, 'cancellation_requires_confirmed_booking');
            $contract = $booking->contract;
            abort_unless($contract && $this->isDeclined($contract), 409, 'contract_has_not_been_rejected');
            abort_unless(! $contract->signed_at && ! $contract->documents->contains(fn ($document) => $document->signed_at !== null), 409, 'signed_contract_cannot_use_rejection_cancellation');

            $existing = EmptyLegCancellationCase::query()->where('booking_id', $bookingId)->lockForUpdate()->first();
            if ($existing) {
                abort_unless(hash_equals((string) $existing->request_idempotency_hash, $hash)
                    && hash_equals((string) $existing->cancellation_reason, $reason), 409, 'cancellation_request_already_exists');

                return $existing;
            }

            $attempt = EmptyLegPaymentAttempt::query()->where('booking_id', $bookingId)
                ->where('purpose', Purpose::Deposit->value)->where('status', AttemptStatus::Succeeded->value)
                ->orderByDesc('id')->lockForUpdate()->first();
            abort_unless($attempt && (int) $attempt->amount_received_minor > 0
                && strtoupper((string) $attempt->amount_received_currency) === strtoupper((string) $booking->currency), 409, 'confirmed_deposit_payment_not_verified');
            $mode = (bool) $booking->is_test ? 'test' : 'live';
            abort_unless((string) $attempt->financial_scope === $mode && (string) $attempt->stripe_mode === $mode
                && (bool) $attempt->livemode === ($mode === 'live'), 409, 'payment_scope_unverified');

            $policy = EmptyLegRefundPolicy::query()->where('trigger', EmptyLegRefundPolicyRegistry::TRIGGER)
                ->where('status', 'active')->lockForUpdate()->first();
            $contractRejection = $contract->events()->where('event', 'signature_declined')->latest('created_at')->value('reason_code')
                ?: 'contract_declined';
            $refundPercent = $policy?->refund_percent;
            $proposed = $refundPercent === null ? null : intdiv((int) $attempt->amount_received_minor * $refundPercent, 100);
            $case = EmptyLegCancellationCase::query()->create([
                'uuid' => (string) Str::uuid(), 'booking_id' => $booking->id, 'contract_id' => $contract->id,
                'payment_attempt_id' => $attempt->id, 'refund_policy_id' => $policy?->id,
                'financial_scope' => $mode, 'status' => $policy ? 'pending_approval' : 'pending_policy',
                'contract_rejection_reason' => $contractRejection, 'cancellation_reason' => $reason,
                'proposed_amount_minor' => $proposed, 'currency' => $booking->currency,
                'request_idempotency_hash' => $hash, 'requested_by_user_id' => $clientId, 'requested_at' => now('UTC'),
            ]);
            $this->record($case, $clientId, 'cancellation_requested', 'contract_rejected', $case->status, $reason);
            $this->events->record('empty_legs.cancellation.requested', 'booking', (int) $booking->id,
                'cancellation-requested:'.$case->uuid, ['booking_id' => (int) $booking->id, 'publication_id' => (int) $booking->publication_id]);

            return $case;
        }, 3);

        return $case->fresh(['booking.client', 'booking.publication.emptyLeg.provider', 'contract', 'attempt', 'policy', 'refund']);
    }

    public function applyActivePolicy(int $caseId, int $actorId): EmptyLegCancellationCase
    {
        return DB::transaction(function () use ($caseId, $actorId): EmptyLegCancellationCase {
            $case = EmptyLegCancellationCase::query()->lockForUpdate()->findOrFail($caseId);
            abort_unless($case->status === 'pending_policy', 409, 'cancellation_not_pending_policy');
            $policy = EmptyLegRefundPolicy::query()->where('trigger', EmptyLegRefundPolicyRegistry::TRIGGER)
                ->where('status', 'active')->lockForUpdate()->firstOrFail();
            $attempt = EmptyLegPaymentAttempt::query()->lockForUpdate()->findOrFail($case->payment_attempt_id);
            abort_unless((string) $attempt->financial_scope === (string) $case->financial_scope, 409, 'payment_scope_unverified');
            $before = $case->status;
            $case->forceFill([
                'refund_policy_id' => $policy->id,
                'proposed_amount_minor' => intdiv((int) $attempt->amount_received_minor * (int) $policy->refund_percent, 100),
                'status' => 'pending_approval',
            ])->save();
            $this->record($case, $actorId, 'cancellation_policy_applied', $before, $case->status, $policy->version);

            return $case->fresh(['booking.client', 'booking.publication.emptyLeg.provider', 'contract', 'attempt', 'policy', 'refund']);
        }, 3);
    }

    public function decline(int $caseId, int $actorId, string $reason): EmptyLegCancellationCase
    {
        return DB::transaction(function () use ($caseId, $actorId, $reason): EmptyLegCancellationCase {
            $case = EmptyLegCancellationCase::query()->lockForUpdate()->findOrFail($caseId);
            abort_unless(in_array($case->status, ['pending_policy', 'pending_approval'], true), 409, 'cancellation_case_not_reviewable');
            $before = $case->status;
            $case->forceFill(['status' => 'declined'])->save();
            $this->record($case, $actorId, 'cancellation_declined', $before, 'declined', $reason);

            return $case->fresh(['booking.client', 'booking.publication.emptyLeg.provider', 'contract', 'attempt', 'policy', 'refund']);
        }, 3);
    }

    public function authorizeAndProcess(int $caseId, int $actorId, string $reference): EmptyLegCancellationCase
    {
        $result = DB::transaction(function () use ($caseId, $actorId, $reference): array {
            $case = EmptyLegCancellationCase::query()->lockForUpdate()->findOrFail($caseId);
            abort_unless($case->status === 'pending_approval', 409, 'cancellation_not_pending_approval');
            abort_unless($case->financial_scope !== 'live' || (bool) config('empty_legs.live_payments_enabled'), 409, 'live_empty_leg_refunds_disabled');
            abort_unless((int) $case->requested_by_user_id !== $actorId, 403, 'requester_cannot_authorize_cancellation');
            $policy = EmptyLegRefundPolicy::query()->whereKey($case->refund_policy_id)->lockForUpdate()->firstOrFail();
            abort_unless($policy->status === 'active', 409, 'refund_policy_not_active');
            $attempt = EmptyLegPaymentAttempt::query()->lockForUpdate()->findOrFail($case->payment_attempt_id);
            abort_unless($attempt->status === AttemptStatus::Succeeded && (string) $attempt->financial_scope === $case->financial_scope
                && (string) $attempt->stripe_mode === $case->financial_scope
                && (bool) $attempt->livemode === ($case->financial_scope === 'live'), 409, 'payment_scope_unverified');
            abort_unless($case->proposed_amount_minor !== null && $case->proposed_amount_minor <= (int) $attempt->amount_received_minor, 409, 'refund_amount_not_approved_by_policy');
            abort_unless(mb_strlen(trim($reference)) >= 8 && mb_strlen(trim($reference)) <= 160, 422, 'authorization_reference_invalid');

            $booking = EmptyLegBooking::query()->lockForUpdate()->findOrFail($case->booking_id);
            abort_unless($booking->status === BookingStatus::Confirmed, 409, 'booking_state_changed');
            $before = $case->status;
            $amount = (int) $case->proposed_amount_minor;
            $case->forceFill([
                'authorized_by_user_id' => $actorId, 'authorization_reference' => trim($reference),
                'approved_amount_minor' => $amount, 'authorized_at' => now('UTC'),
            ]);

            if ($amount === 0) {
                $case->status = 'cancelled';
                $case->cancelled_at = now('UTC');
                $case->seat_released_at = now('UTC');
                $booking->forceFill(['status' => BookingStatus::Cancelled, 'cancelled_at' => now('UTC'), 'cancellation_reason' => $case->cancellation_reason])->save();
                $leg = EmptyLeg::query()->lockForUpdate()->findOrFail((int) $booking->publication()->value('empty_leg_id'));
                $this->protection->lockAircraft($leg);
                $this->protection->synchronize($leg, now('UTC')->toImmutable());
                $this->events->record('empty_legs.booking.cancelled', 'booking', (int) $booking->id,
                    'cancellation-completed:'.$case->uuid, ['booking_id' => (int) $booking->id, 'publication_id' => (int) $booking->publication_id]);
                $case->save();
                $this->record($case, $actorId, 'cancellation_authorized_without_refund', $before, $case->status, $reference);

                return ['case' => $case->fresh(['booking.client', 'booking.publication.emptyLeg.provider', 'contract', 'attempt', 'policy', 'refund']), 'refund_id' => null];
            }

            abort_unless(! $attempt->refunds()->whereIn('status', ['pending', 'processing', 'succeeded'])->exists(), 409, 'payment_already_refunded_or_refund_pending');
            $refund = EmptyLegRefund::query()->create([
                'uuid' => (string) Str::uuid(), 'payment_attempt_id' => $attempt->id, 'booking_id' => $booking->id,
                'amount_minor' => $amount, 'currency' => $case->currency, 'status' => 'pending', 'reason' => 'admin_requested',
                'reason_details' => 'Cancellation case '.$case->uuid.'; authorization '.$reference,
                'request_idempotency_hash' => hash('sha256', 'cancellation-refund:'.$case->uuid),
                'requested_by_user_id' => $actorId, 'stripe_idempotency_key' => 'empty-leg-cancel:'.$case->uuid,
                'requested_at' => now('UTC'),
            ]);
            $case->forceFill(['refund_id' => $refund->id, 'status' => 'refund_processing', 'refund_requested_at' => now('UTC')])->save();
            $booking->forceFill(['financial_status' => 'refund_pending'])->save();
            $this->record($case, $actorId, 'cancellation_refund_authorized', $before, $case->status, $reference);
            $this->events->record('empty_legs.refund.requested', 'booking', (int) $booking->id,
                'cancellation-refund-requested:'.$case->uuid, ['booking_id' => (int) $booking->id, 'publication_id' => (int) $booking->publication_id]);

            return ['case' => $case->fresh(['booking.client', 'booking.publication.emptyLeg.provider', 'contract', 'attempt', 'policy', 'refund']), 'refund_id' => $refund->id];
        }, 3);

        if ($result['refund_id'] !== null) {
            $this->refunds->process((int) $result['refund_id']);
        }

        return EmptyLegCancellationCase::query()->with(['booking.client', 'booking.publication.emptyLeg.provider', 'contract', 'attempt', 'policy', 'refund'])->findOrFail($caseId);
    }

    /** Called inside the Stripe refund reconciliation transaction after a confirmed success. */
    public function finalizeRefund(EmptyLegRefund $refund, EmptyLegBooking $booking, EmptyLeg $leg): void
    {
        $case = EmptyLegCancellationCase::query()->where('refund_id', $refund->id)->lockForUpdate()->first();
        if (! $case || $case->status === 'cancelled') return;
        if ((bool) $booking->is_test !== ($case->financial_scope === 'test')
            || (string) $refund->attempt->financial_scope !== $case->financial_scope
            || (int) $refund->amount_minor !== (int) $case->approved_amount_minor
            || strtoupper((string) $refund->currency) !== strtoupper((string) $case->currency)) {
            $before = $case->status;
            $case->forceFill(['status' => 'review_required'])->save();
            $this->record($case, null, 'cancellation_refund_scope_mismatch', $before, 'review_required', 'refund_scope_or_amount_mismatch');
            $this->events->record('empty_legs.refund.review_required', 'booking', (int) $booking->id,
                'cancellation-refund-mismatch:'.$case->uuid, ['booking_id' => (int) $booking->id, 'publication_id' => (int) $booking->publication_id]);
            return;
        }
        if ($refund->status->value !== 'succeeded') {
            if ($refund->status->value === 'failed') {
                $before = $case->status;
                $case->forceFill(['status' => 'review_required'])->save();
                $this->record($case, null, 'cancellation_refund_review_required', $before, 'review_required', $refund->failure_code);
                $this->events->record('empty_legs.refund.review_required', 'booking', (int) $booking->id,
                    'cancellation-refund-review:'.$case->uuid, ['booking_id' => (int) $booking->id, 'publication_id' => (int) $booking->publication_id]);
            }
            return;
        }

        $before = $case->status;
        $booking->forceFill([
            'status' => BookingStatus::Cancelled, 'cancelled_at' => now('UTC'),
            'cancellation_reason' => $case->cancellation_reason,
        ])->save();
        $now = now('UTC')->toImmutable();
        $this->protection->synchronize($leg, $now);
        $case->forceFill([
            'status' => 'cancelled', 'refund_completed_at' => now('UTC'),
            'cancelled_at' => now('UTC'), 'seat_released_at' => now('UTC'),
        ])->save();
        $this->record($case, null, 'cancellation_refund_completed', $before, 'cancelled', null);
        $this->events->record('empty_legs.booking.cancelled', 'booking', (int) $booking->id,
            'cancellation-completed:'.$case->uuid, ['booking_id' => (int) $booking->id, 'publication_id' => (int) $booking->publication_id]);
    }

    public function markRefundFailure(int $refundId, ?string $failureCode): void
    {
        DB::transaction(function () use ($refundId, $failureCode): void {
            $case = EmptyLegCancellationCase::query()->where('refund_id', $refundId)->lockForUpdate()->first();
            if (! $case || in_array($case->status, ['cancelled', 'review_required'], true)) return;
            $before = $case->status;
            $case->forceFill(['status' => 'review_required'])->save();
            EmptyLegBooking::query()->whereKey($case->booking_id)->update(['financial_status' => 'review_required']);
            $this->record($case, null, 'cancellation_refund_review_required', $before, 'review_required', $failureCode);
            $this->events->record('empty_legs.refund.review_required', 'booking', (int) $case->booking_id,
                'cancellation-refund-review:'.$case->uuid, ['booking_id' => (int) $case->booking_id]);
        }, 3);
    }

    public function history(EmptyLegCancellationCase $case): array
    {
        return EmptyLegContractEvent::query()->with('actor:id,name')
            ->where('empty_leg_booking_id', $case->booking_id)
            ->where('event', 'like', 'cancellation_%')
            ->orderBy('created_at')->get()->map(fn (EmptyLegContractEvent $event) => [
                'event' => $event->event, 'from_status' => $event->from_status, 'to_status' => $event->to_status,
                'reason' => $event->reason_code, 'actor' => $event->actor?->name,
                'created_at' => $event->created_at?->toIso8601String(),
            ])->all();
    }

    private function isDeclined(EmptyLegContract $contract): bool
    {
        return $contract->status === 'declined'
            || $contract->documents->contains(fn ($document) => $document->signature_status === 'declined');
    }

    private function record(EmptyLegCancellationCase $case, ?int $actorId, string $event, ?string $from, string $to, ?string $reason): void
    {
        EmptyLegContractEvent::query()->create([
            'contract_id' => $case->contract_id, 'empty_leg_booking_id' => $case->booking_id,
            'actor_user_id' => $actorId, 'event' => $event, 'from_status' => $from, 'to_status' => $to,
            'reason_code' => $reason ? mb_substr($reason, 0, 80) : null,
            'idempotency_key_hash' => hash('sha256', $event.':'.$case->uuid.':'.$actorId.':'.$to),
            'metadata' => [
                'case_uuid' => $case->uuid, 'financial_scope' => $case->financial_scope,
                'policy_version' => $case->policy?->version,
                'proposed_amount_minor' => $case->proposed_amount_minor,
                'approved_amount_minor' => $case->approved_amount_minor,
                'currency' => $case->currency,
            ],
            'created_at' => now('UTC'),
        ]);
    }
}
