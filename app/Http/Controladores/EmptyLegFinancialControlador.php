<?php

namespace App\Http\Controladores;

use App\Modelos\EmptyLeg;
use App\Modelos\EmptyLegBooking;
use App\Modelos\EmptyLegFinancialAudit;
use App\Modelos\EmptyLegFinancialException;
use App\Modelos\EmptyLegPaymentAttempt;
use App\Modelos\EmptyLegPaymentReconciliation;
use App\Modelos\EmptyLegRefund;
use App\Servicios\EmptyLegs\EmptyLegPaymentGateway;
use App\Servicios\EmptyLegs\EmptyLegPaymentWebhookService;
use App\Servicios\EmptyLegs\EmptyLegRefundService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class EmptyLegFinancialControlador extends ControladorBase
{
    public function __construct(private readonly EmptyLegPaymentGateway $gateway, private readonly EmptyLegPaymentWebhookService $webhooks) {}

    public function providerSummary(Request $request): JsonResponse
    {
        $providerId = $this->resolvedProviderIdOrAbort($request, 403);
        $scopes = app(\App\Servicios\EmptyLegs\EmptyLegTestAuthorization::class)
            ->providerAllowedScopes((int) $providerId)['allowed_scopes'];
        $financialScopes = [];
        foreach ($scopes as $scope) {
            $isTest = $scope === 'test';
            $bookings = $this->providerBookings($request)->where('is_test', $isTest);
            $financialScopes[$scope] = [
                'financial_scope' => $scope,
                'currencies' => $this->summary($bookings),
            ];
        }

        return $this->ok(['financial_scopes' => $financialScopes]);
    }

    public function providerLegSummary(Request $request, int $leg): JsonResponse
    {
        $providerId = $this->resolvedProviderIdOrAbort($request, 403);
        $publication = EmptyLeg::query()->where('provider_id', $providerId)->whereKey($leg)->firstOrFail();
        $isTest = (bool) $publication->is_test;
        abort_unless(app(\App\Servicios\EmptyLegs\EmptyLegTestAuthorization::class)
            ->providerCanAccessScope((int) $providerId, $isTest), 403,
        $isTest ? 'empty_leg_test_provider_not_authorized' : 'provider_commercial_approval_required');
        abort_unless((bool) $publication->publication?->is_test === $isTest, 409, 'empty_leg_scope_mismatch');

        $bookings = EmptyLegBooking::query()->where('is_test', $isTest)
            ->whereHas('publication', fn ($q) => $q->where('empty_leg_id', $leg)->where('is_test', $isTest));

        return $this->ok([
            'financial_scope' => $isTest ? 'test' : 'live',
            'is_test' => $isTest,
            'currencies' => $this->summary($bookings),
        ]);
    }

    public function providerPayments(Request $request, int $booking): JsonResponse
    {
        $providerId = $this->resolvedProviderIdOrAbort($request, 403);
        $owned = $this->providerBookings($request)->whereKey($booking)->exists();
        abort_unless($owned, 404);

        return $this->ok(['payments' => EmptyLegPaymentAttempt::query()->with('refunds')
            ->where('booking_id', $booking)->orderByDesc('id')->get()->map(fn ($p) => $this->paymentDto($p, false))]);
    }

    public function providerRefunds(Request $request, int $booking): JsonResponse
    {
        abort_unless($this->providerBookings($request)->whereKey($booking)->exists(), 404);

        return $this->ok(['refunds' => EmptyLegRefund::query()->with('attempt')->where('booking_id', $booking)->orderByDesc('id')->get()->map(fn ($r) => $this->refundDto($r, false))]);
    }

    public function adminSummary(): JsonResponse
    {
        return $this->ok(['scope' => 'all bookings, including expired and cancelled; amounts in minor units; no provider payout implication',
            'currencies' => $this->summary(EmptyLegBooking::query()->where('is_test', false), true)]);
    }

    public function adminPayments(Request $request): JsonResponse
    {
        $filters = $request->validate($this->filterRules());
        $query = EmptyLegPaymentAttempt::query()->with(['booking.publication.emptyLeg'])
            ->whereHas('booking', fn ($q) => $this->applyBookingFilters($q->where('is_test', false), $filters));
        if (isset($filters['purpose'])) {
            $query->where('purpose', $filters['purpose']);
        }
        if (isset($filters['payment_status'])) {
            $query->where('status', $filters['payment_status']);
        }
        if (isset($filters['payment_from'])) {
            $query->whereDate('paid_at', '>=', $filters['payment_from']);
        }
        if (isset($filters['payment_to'])) {
            $query->whereDate('paid_at', '<=', $filters['payment_to']);
        }

        return $this->ok(['payments' => $query->orderByDesc('id')->paginate(min(100, (int) ($filters['per_page'] ?? 25)))->through(fn ($p) => $this->paymentDto($p))]);
    }

    public function adminPayment(string $payment): JsonResponse
    {
        $p = EmptyLegPaymentAttempt::query()->with('refunds')->where('uuid', $payment)->whereHas('booking', fn ($q) => $q->where('is_test', false))->firstOrFail();

        return $this->ok(['payment' => $this->paymentDto($p)]);
    }

    public function adminRefunds(Request $request): JsonResponse
    {
        $filters = $request->validate($this->filterRules() + ['refund_status' => ['sometimes', Rule::in(['pending', 'processing', 'succeeded', 'failed'])], 'refund_from' => ['sometimes', 'date'], 'refund_to' => ['sometimes', 'date'], 'exception_status' => ['sometimes', Rule::in(['open', 'resolved'])], 'exception_type' => ['sometimes', 'string', 'max:40']]);
        $query = EmptyLegRefund::query()->with(['attempt', 'booking.publication.emptyLeg'])
            ->whereHas('booking', fn ($q) => $this->applyBookingFilters($q->where('is_test', false), $filters));
        if (isset($filters['purpose'])) {
            $query->whereHas('attempt', fn ($q) => $q->where('purpose', $filters['purpose']));
        }
        if (isset($filters['payment_status'])) {
            $query->whereHas('attempt', fn ($q) => $q->where('status', $filters['payment_status']));
        }
        if (isset($filters['payment_from'])) {
            $query->whereHas('attempt', fn ($q) => $q->whereDate('paid_at', '>=', $filters['payment_from']));
        }
        if (isset($filters['payment_to'])) {
            $query->whereHas('attempt', fn ($q) => $q->whereDate('paid_at', '<=', $filters['payment_to']));
        }
        if (isset($filters['exception_status'])) {
            $query->whereHas('booking.financialExceptions', fn ($q) => $q->where('status', $filters['exception_status']));
        }
        if (isset($filters['exception_type'])) {
            $query->whereHas('booking.financialExceptions', fn ($q) => $q->where('exception_type', $filters['exception_type']));
        }
        if (isset($filters['refund_status'])) {
            $query->where('status', $filters['refund_status']);
        }
        if (isset($filters['refund_from'])) {
            $query->whereDate('refunded_at', '>=', $filters['refund_from']);
        }
        if (isset($filters['refund_to'])) {
            $query->whereDate('refunded_at', '<=', $filters['refund_to']);
        }

        return $this->ok(['refunds' => $query->orderByDesc('id')->paginate(min(100, (int) ($filters['per_page'] ?? 25)))->through(fn ($r) => $this->refundDto($r))]);
    }

    public function adminRefund(string $refund): JsonResponse
    {
        return $this->ok(['refund' => $this->refundDto(EmptyLegRefund::query()->where('uuid', $refund)->firstOrFail())]);
    }

    public function adminExceptions(Request $request): JsonResponse
    {
        $filters = $request->validate($this->filterRules() + ['exception_status' => ['sometimes', Rule::in(['open', 'resolved'])], 'exception_type' => ['sometimes', 'string', 'max:40']]);
        $query = EmptyLegFinancialException::query()->with('booking.publication.emptyLeg')
            ->where(function ($scope) use ($filters) {
                $hasBookingFilters = isset($filters['booking_id']) || isset($filters['provider_id']) || isset($filters['publication_id'])
                    || isset($filters['currency']) || isset($filters['financial_status']) || isset($filters['operational_status'])
                    || isset($filters['booking_from']) || isset($filters['booking_to']);
                if (! $hasBookingFilters) {
                    $scope->whereNull('booking_id')->orWhereHas('booking', fn ($q) => $this->applyBookingFilters($q, $filters));
                } else {
                    $scope->whereHas('booking', fn ($q) => $this->applyBookingFilters($q, $filters));
                }
            });
        if (isset($filters['exception_status'])) {
            $query->where('status', $filters['exception_status']);
        }
        if (isset($filters['exception_type'])) {
            $query->where('exception_type', $filters['exception_type']);
        }
        if (isset($filters['purpose'])) {
            $query->whereHas('attempt', fn ($q) => $q->where('purpose', $filters['purpose']));
        }
        if (isset($filters['payment_status'])) {
            $query->whereHas('attempt', fn ($q) => $q->where('status', $filters['payment_status']));
        }

        return $this->ok(['exceptions' => $query->orderByDesc('id')->paginate(min(100, (int) ($filters['per_page'] ?? 25)))->through(fn ($e) => $this->exceptionDto($e))]);
    }

    public function adminException(string $exception): JsonResponse
    {
        return $this->ok(['exception' => $this->exceptionDto(EmptyLegFinancialException::query()->findOrFail($exception))]);
    }

    public function charterExceptions(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['sometimes', Rule::in(['open', 'resolved'])], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $query = DB::table('charter_payment_exceptions')->orderByDesc('id');
        if (isset($data['status'])) {
            $query->where('status', $data['status']);
        }

        return $this->ok(['charter_payment_exceptions' => $query->paginate((int) ($data['per_page'] ?? 25))]);
    }

    public function reconcileCharterException(Request $request, int $exception): JsonResponse
    {
        $row = DB::table('charter_payment_exceptions')->where('id', $exception)->first();
        abort_unless($row, 404);
        $remote = $this->gateway->retrievePaymentIntent((string) $row->stripe_payment_intent_id, 'live');
        $verified = ($remote->status ?? null) === 'succeeded'
            && (int) ($remote->amount_received ?? 0) === (int) $row->amount_minor
            && strtoupper((string) ($remote->currency ?? '')) === strtoupper((string) $row->currency);
        $details = json_decode((string) ($row->details ?? '{}'), true) ?: [];
        $details['last_reconciliation'] = ['actor_user_id' => $request->user()->id, 'verified_received' => $verified,
            'remote_status' => (string) ($remote->status ?? ''), 'remote_amount_received_minor' => (int) ($remote->amount_received ?? 0),
            'remote_currency' => strtoupper((string) ($remote->currency ?? '')), 'observed_at' => now('UTC')->toISOString(),
            'operationally_confirmed' => false, 'refund_policy_applied' => false];
        DB::table('charter_payment_exceptions')->where('id', $row->id)->update(['details' => json_encode($details), 'updated_at' => now()]);
        $this->audit($request, 'charter_payment.reconciled', $row, null, null, null, $details['last_reconciliation'],
            'Revisión de Stripe; permanece abierta a la espera de resolución operativa y política aprobada');

        return $this->ok(['outcome' => $verified ? 'payment_verified_exception_remains_open' : 'payment_mismatch_exception_remains_open',
            'exception_id' => $row->id, 'status' => 'open', 'operationally_confirmed' => false]);
    }

    public function createRefund(Request $request, string $payment): JsonResponse
    {
        $data = $request->validate(['amount_minor' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'min:5', 'max:1000']]);
        $key = trim((string) $request->header('Idempotency-Key', ''));
        abort_if(strlen($key) < 8 || strlen($key) > 255, 422, 'valid_idempotency_key_required');
        $hash = hash('sha256', $key);
        $refund = DB::transaction(function () use ($request, $payment, $data, $hash) {
            $attempt = EmptyLegPaymentAttempt::query()->where('uuid', $payment)->firstOrFail();
            $booking = EmptyLegBooking::query()->lockForUpdate()->findOrFail($attempt->booking_id);
            $attempt = EmptyLegPaymentAttempt::query()->whereKey($attempt->id)->lockForUpdate()->firstOrFail();
            if ($attempt->purpose->value === 'deposit'
                && $booking->contract()->where('status', 'declined')->exists()) {
                abort(409, 'contract_rejection_requires_cancellation_authorization');
            }
            $mode = $this->validatedAttemptMode($attempt, $booking);
            abort_unless($mode !== 'test' || (bool) config('empty_legs.test_payments_enabled'), 409, 'test_refunds_disabled');
            $existing = EmptyLegRefund::query()->where('request_idempotency_hash', $hash)->first();
            if ($existing) {
                abort_unless((int) $existing->payment_attempt_id === (int) $attempt->id
                    && (int) $existing->amount_minor === (int) $data['amount_minor']
                    && hash_equals((string) $existing->reason_details, (string) $data['reason']), 409, 'idempotency_key_payload_mismatch');

                return $existing;
            }
            abort_unless($attempt->status->value === 'succeeded' && $attempt->stripe_payment_intent_id
                && (bool) $attempt->livemode === ($mode === 'live') && (int) $attempt->amount_received_minor > 0, 409, 'payment_not_refundable');
            abort_unless(strtoupper((string) $attempt->amount_received_currency) === strtoupper((string) $attempt->currency), 409, 'payment_currency_unverified');
            $used = (int) $attempt->refunds()->whereIn('status', ['succeeded', 'pending', 'processing', 'failed'])->sum('amount_minor');
            abort_if($used + (int) $data['amount_minor'] > (int) $attempt->amount_received_minor, 422, 'refund_exceeds_available_amount');
            $refund = EmptyLegRefund::query()->create([
                'uuid' => (string) Str::uuid(), 'payment_attempt_id' => $attempt->id, 'booking_id' => $booking->id,
                'amount_minor' => (int) $data['amount_minor'], 'currency' => $attempt->currency, 'status' => 'pending',
                'reason' => 'admin_requested', 'reason_details' => $data['reason'], 'request_idempotency_hash' => $hash,
                'requested_by_user_id' => $request->user()->id,
                'stripe_idempotency_key' => 'empty-leg-refund:'.Str::uuid(), 'requested_at' => now('UTC'),
            ]);
            $booking->financial_status = 'refund_pending';
            $booking->save();
            $this->audit($request, 'refund.requested', $refund, $booking, $attempt, null, $refund->only(['uuid', 'amount_minor', 'currency', 'status', 'reason', 'reason_details']), $data['reason']);

            return $refund;
        }, 3);
        $beforeProcess = $refund->only(['status', 'stripe_refund_id', 'amount_minor']);
        app(EmptyLegRefundService::class)->process((int) $refund->id);
        $refund->refresh();
        $this->audit($request, 'refund.reconciled', $refund, $refund->booking, $refund->attempt, $beforeProcess,
            $refund->only(['status', 'stripe_refund_id', 'amount_minor']), 'Procesamiento de obligación de reembolso');

        return $this->ok(['refund' => $this->refundDto($refund)], 202);
    }

    public function reconcilePayment(Request $request, string $payment): JsonResponse
    {
        $attempt = EmptyLegPaymentAttempt::query()->where('uuid', $payment)->firstOrFail();
        $mode = $this->validatedAttemptMode($attempt, $attempt->booking);
        $before = $attempt->only(['status', 'amount_received_minor', 'amount_received_currency']);
        $intent = $attempt->stripe_payment_intent_id
            ? $this->gateway->retrievePaymentIntent($attempt->stripe_payment_intent_id, $mode)
            : $this->gateway->findPaymentIntent((string) $attempt->uuid, $mode);
        if (! $intent) {
            EmptyLegPaymentReconciliation::query()->create(['payment_attempt_id' => $attempt->id, 'stripe_event_type' => 'admin.reconcile',
                'source' => 'admin', 'status' => 'review_required', 'outcome_code' => 'remote_payment_intent_not_found', 'processed_at' => now('UTC')]);
            $this->audit($request, 'payment.reconciled', $attempt, $attempt->booking, $attempt, null, ['outcome' => 'not_found'], 'Admin reconciliation');

            return $this->ok(['outcome' => 'not_found', 'payment' => $this->paymentDto($attempt->fresh())]);
        }
        $this->webhooks->applyIntent($intent, 'admin.reconcile', null, (int) ($intent->created ?? now('UTC')->timestamp), 'admin_reconcile', null, $mode === 'live');
        $attempt->refresh();
        $this->audit($request, 'payment.reconciled', $attempt, $attempt->booking, $attempt, $before, $attempt->only(['status', 'amount_received_minor', 'amount_received_currency']), 'Admin reconciliation');

        return $this->ok(['outcome' => 'reconciled', 'payment' => $this->paymentDto($attempt->fresh('refunds'))]);
    }

    public function reconcileRefund(Request $request, string $refund): JsonResponse
    {
        $row = EmptyLegRefund::query()->with('attempt')->where('uuid', $refund)->firstOrFail();
        $mode = $this->validatedAttemptMode($row->attempt, $row->booking);
        $before = $row->only(['status', 'stripe_refund_id', 'amount_minor']);
        $remote = $row->stripe_refund_id ? $this->gateway->retrieveRefund($row->stripe_refund_id, $mode)
            : $this->gateway->findRefund((string) $row->attempt->stripe_payment_intent_id, (string) $row->uuid, $mode);
        if (! $remote) {
            EmptyLegFinancialException::query()->updateOrCreate(['payment_attempt_id' => $row->payment_attempt_id, 'exception_type' => 'refund_reconciliation'],
                ['booking_id' => $row->booking_id, 'stripe_payment_intent_id' => $row->attempt->stripe_payment_intent_id, 'status' => 'open',
                    'amount_minor' => $row->amount_minor, 'currency' => $row->currency, 'code' => 'stripe_refund_not_found_during_reconciliation']);
            EmptyLegBooking::query()->whereKey($row->booking_id)->update(['financial_status' => 'review_required']);
            $outcome = 'not_found_review_required';
        } else {
            $this->webhooks->applyRefund($remote, null, 'admin.refund_reconcile', 'admin_reconcile', null, $mode === 'live');
            $row->refresh();
            $outcome = 'reconciled';
        }
        $this->audit($request, 'refund.reconciled', $row, $row->booking, $row->attempt, $before,
            $row->fresh()->only(['status', 'stripe_refund_id', 'amount_minor']), 'Admin reconciliation');

        return $this->ok(['outcome' => $outcome, 'refund' => $this->refundDto($row->fresh())]);
    }

    public function resolveException(Request $request, string $exception): JsonResponse
    {
        $data = $request->validate(['resolution_note' => ['required', 'string', 'min:10', 'max:2000']]);
        $row = EmptyLegFinancialException::query()->with(['booking', 'attempt'])->findOrFail($exception);
        abort_unless($row->status === 'open', 409, 'exception_not_open');
        $hasOutstanding = ($row->attempt && in_array($row->attempt->status->value, ['creating', 'pending', 'requires_action', 'processing'], true))
            || ($row->attempt && $row->attempt->refunds()->whereIn('status', ['pending', 'processing', 'failed'])->exists());
        abort_if($hasOutstanding, 409, 'financial_obligation_unresolved');
        $before = $row->only(['status', 'resolved_at']);
        $row->status = 'resolved';
        $row->resolved_at = now('UTC');
        $row->resolved_by_user_id = $request->user()->id;
        $row->resolution_note = $data['resolution_note'];
        $row->save();
        $this->audit($request, 'exception.resolved', $row, $row->booking, $row->attempt, $before, $row->only(['status', 'resolved_at', 'resolution_note']), $data['resolution_note']);

        return $this->ok(['exception' => $this->exceptionDto($row)]);
    }

    private function providerBookings(Request $request): Builder
    {
        $providerId = $this->resolvedProviderIdOrAbort($request, 403);
        $scopes = app(\App\Servicios\EmptyLegs\EmptyLegTestAuthorization::class)->providerAllowedScopes((int) $providerId)['allowed_scopes'];
        abort_unless($scopes !== [], 403, 'EMPTY_LEG_PROVIDER_HAS_NO_ALLOWED_SCOPE');
        $testScopes = array_map(static fn (string $scope): bool => $scope === 'test', $scopes);

        return EmptyLegBooking::query()->whereIn('is_test', $testScopes)
            ->whereHas('publication.emptyLeg', fn ($q) => $q->where('provider_id', $providerId)
                ->whereColumn('empty_legs.is_test', 'empty_leg_bookings.is_test'));
    }

    private function validatedAttemptMode(EmptyLegPaymentAttempt $attempt, ?EmptyLegBooking $booking = null): string
    {
        $booking ??= $attempt->booking;
        $mode = (string) $attempt->stripe_mode;
        abort_unless(in_array($mode, ['test', 'live'], true) && (string) $attempt->financial_scope === $mode,
            409, 'payment_attempt_scope_unverified');
        abort_unless($booking && ((bool) $booking->is_test ? 'test' : 'live') === $mode
            && (bool) $attempt->livemode === ($mode === 'live'), 409, 'payment_attempt_scope_mismatch');

        return $mode;
    }

    private function summary(Builder $bookings, bool $includeUnlinkedExceptions = false): array
    {
        $rows = (clone $bookings)->selectRaw("currency, count(*) as booking_count, sum(total_minor) as contracted_minor, sum(paid_minor) as received_minor, sum(refunded_minor) as refunded_minor, sum(case when status = 'confirmed' or (status = 'held' and expires_at > ?) then greatest(total_minor - paid_minor, 0) else 0 end) as outstanding_minor", [now('UTC')])
            ->groupBy('currency')->get()->keyBy('currency');
        $result = [];
        foreach (['MXN', 'USD'] as $currency) {
            $r = $rows->get($currency);
            $bookingIds = (clone $bookings)->where('currency', $currency)->select('id');
            $pending = EmptyLegRefund::query()->whereIn('booking_id', $bookingIds)->whereIn('status', ['pending', 'processing', 'failed'])->sum('amount_minor');
            $exceptions = EmptyLegFinancialException::query()->where('status', 'open');
            if ($includeUnlinkedExceptions) {
                $exceptions->where(function ($scope) use ($bookingIds, $currency) {
                    $scope->whereIn('booking_id', clone $bookingIds)
                        ->orWhere(fn ($unlinked) => $unlinked->whereNull('booking_id')->where('currency', $currency));
                });
            } else {
                $exceptions->whereIn('booking_id', clone $bookingIds);
            }
            $open = $exceptions->count();
            $processing = EmptyLegPaymentAttempt::query()->whereIn('booking_id', $bookingIds)->whereIn('status', ['creating', 'pending', 'requires_action', 'processing'])->count();
            $result[$currency] = ['booking_count' => (int) ($r->booking_count ?? 0), 'contracted_minor' => (int) ($r->contracted_minor ?? 0),
                'received_minor' => (int) ($r->received_minor ?? 0), 'refunded_minor' => (int) ($r->refunded_minor ?? 0),
                'net_received_minor' => (int) ($r->received_minor ?? 0) - (int) ($r->refunded_minor ?? 0),
                'outstanding_minor' => (int) ($r->outstanding_minor ?? 0), 'pending_refund_obligations_minor' => (int) $pending,
                'open_exceptions' => (int) $open, 'processing_payments' => (int) $processing,
                'settled_bookings' => (int) (clone $bookings)->where('currency', $currency)->where('financial_status', 'paid')->count()];
        }

        return $result;
    }

    private function filterRules(): array
    {
        return ['provider_id' => ['sometimes', 'integer', 'min:1'], 'publication_id' => ['sometimes', 'integer', 'min:1'], 'booking_id' => ['sometimes', 'integer', 'min:1'],
            'operational_status' => ['sometimes', Rule::in(['held', 'confirmed', 'cancelled', 'expired'])],
            'financial_status' => ['sometimes', Rule::in(['unpaid', 'processing', 'partially_paid', 'paid', 'refund_pending', 'partially_refunded', 'refunded', 'review_required'])],
            'payment_status' => ['sometimes', Rule::in(['creating', 'pending', 'requires_action', 'processing', 'succeeded', 'failed', 'cancelled'])],
            'currency' => ['sometimes', Rule::in(['MXN', 'USD'])], 'purpose' => ['sometimes', Rule::in(['deposit', 'balance', 'full'])],
            'booking_from' => ['sometimes', 'date'], 'booking_to' => ['sometimes', 'date'], 'payment_from' => ['sometimes', 'date'], 'payment_to' => ['sometimes', 'date'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']];
    }

    private function applyBookingFilters(Builder $q, array $f): Builder
    {
        if (isset($f['booking_id'])) {
            $q->whereKey($f['booking_id']);
        }
        if (isset($f['currency'])) {
            $q->where('currency', $f['currency']);
        }
        if (isset($f['financial_status'])) {
            $q->where('financial_status', $f['financial_status']);
        }
        if (isset($f['operational_status'])) {
            $q->where('status', $f['operational_status']);
        }
        if (isset($f['booking_from'])) {
            $q->whereDate('created_at', '>=', $f['booking_from']);
        }
        if (isset($f['booking_to'])) {
            $q->whereDate('created_at', '<=', $f['booking_to']);
        }
        if (isset($f['publication_id']) || isset($f['provider_id'])) {
            $q->whereHas('publication', function ($p) use ($f) {
                if (isset($f['publication_id'])) {
                    $p->whereKey($f['publication_id']);
                }
                if (isset($f['provider_id'])) {
                    $p->whereHas('emptyLeg', fn ($l) => $l->where('provider_id', $f['provider_id']));
                }
            });
        }

        return $q;
    }

    private function paymentDto(EmptyLegPaymentAttempt $p, bool $includeReasonDetails = true): array
    {
        return ['id' => $p->uuid, 'booking_id' => $p->booking_id, 'purpose' => $p->purpose->value, 'status' => $p->status->value,
            'financial_scope' => (string) $p->financial_scope,
            'currency' => $p->currency, 'amount_requested_minor' => (int) $p->amount_requested_minor,
            'amount_received_minor' => (int) $p->amount_received_minor, 'amount_received_currency' => $p->amount_received_currency,
            'paid_at' => $p->paid_at?->toISOString(), 'created_at' => $p->created_at?->toISOString(),
            'refunds' => $p->relationLoaded('refunds') ? $p->refunds->map(fn ($r) => $this->refundDto($r, $includeReasonDetails))->values() : []];
    }

    private function refundDto(EmptyLegRefund $r, bool $includeReasonDetails = true): array
    {
        return ['id' => $r->uuid, 'booking_id' => $r->booking_id, 'payment_id' => $r->attempt?->uuid,
            'financial_scope' => $r->attempt?->financial_scope,
            'amount_minor' => (int) $r->amount_minor, 'currency' => $r->currency, 'status' => $r->status->value,
            'reason' => $r->reason, 'reason_details' => $includeReasonDetails ? $r->reason_details : null, 'failure_code' => $r->failure_code,
            'requested_at' => $r->requested_at?->toISOString(), 'refunded_at' => $r->refunded_at?->toISOString()];
    }

    private function exceptionDto(EmptyLegFinancialException $e): array
    {
        return ['id' => $e->id, 'booking_id' => $e->booking_id, 'payment_id' => $e->attempt?->uuid,
            'type' => $e->exception_type, 'status' => $e->status, 'code' => $e->code, 'amount_minor' => $e->amount_minor,
            'currency' => $e->currency, 'details' => $e->details, 'resolution_note' => $e->resolution_note,
            'resolved_at' => $e->resolved_at?->toISOString(), 'created_at' => $e->created_at?->toISOString()];
    }

    private function audit(Request $request, string $action, object $resource, ?EmptyLegBooking $booking, ?EmptyLegPaymentAttempt $attempt, ?array $before, ?array $after, ?string $reason): void
    {
        if (! Schema::hasTable('empty_leg_financial_audits')) {
            return;
        }
        EmptyLegFinancialAudit::query()->create(['correlation_id' => (string) Str::uuid(), 'actor_user_id' => $request->user()?->id,
            'action' => $action, 'resource_type' => class_basename($resource), 'resource_id' => (string) ($resource->uuid ?? $resource->id),
            'booking_id' => $booking?->id, 'payment_attempt_id' => $attempt?->id,
            'refund_id' => $resource instanceof EmptyLegRefund ? $resource->id : null, 'reason' => $reason,
            'before_state' => $before, 'after_state' => $after, 'result' => 'success']);
    }
}
