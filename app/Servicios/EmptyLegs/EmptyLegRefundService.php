<?php

namespace App\Servicios\EmptyLegs;

use App\Enumeraciones\EmptyLegFinancialStatus;
use App\Modelos\EmptyLegBooking;
use App\Modelos\EmptyLegFinancialException;
use App\Modelos\EmptyLegPaymentAttempt;
use App\Modelos\EmptyLegRefund;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\ApiErrorException;
use Throwable;

class EmptyLegRefundService
{
    public function __construct(
        private readonly EmptyLegPaymentGateway $gateway,
        private readonly EmptyLegPaymentWebhookService $webhooks,
    ) {}

    public function process(int $refundId): void
    {
        // Stable lock order serializes refund capacity for every attempt without locking over Stripe I/O.
        $refund = DB::transaction(function () use ($refundId) {
            $bookingId = EmptyLegRefund::query()->whereKey($refundId)->value('booking_id');
            if (! $bookingId) {
                return null;
            }
            $booking = EmptyLegBooking::query()->lockForUpdate()->find($bookingId);
            $refund = EmptyLegRefund::query()->whereKey($refundId)->first();
            if (! $booking || ! $refund) {
                return null;
            }
            $attempt = EmptyLegPaymentAttempt::query()->whereKey($refund->payment_attempt_id)->lockForUpdate()->first();
            $refund = EmptyLegRefund::query()->whereKey($refundId)->lockForUpdate()->first();
            if (! $attempt || ! $refund || $refund->status->value === 'succeeded'
                || ($refund->next_retry_at && $refund->next_retry_at->isFuture())
                || ($refund->status->value === 'failed' && (int) $refund->retry_count >= 8)) {
                return null;
            }
            $mode = (string) $attempt->stripe_mode;
            $scope = (bool) $booking->is_test ? 'test' : 'live';
            if (! in_array($mode, ['test', 'live'], true) || $mode !== $scope
                || (string) $attempt->financial_scope !== $scope
                || (bool) $attempt->livemode !== ($scope === 'live')) {
                $refund->status = 'failed';
                $refund->failure_code = 'payment_scope_unverified';
                $refund->next_retry_at = null;
                $refund->save();
                return null;
            }

            $committed = (int) $attempt->refunds()->where('status', 'succeeded')->sum('amount_minor');
            $otherObligations = (int) $attempt->refunds()->where('id', '!=', $refund->id)
                ->whereIn('status', ['pending', 'processing', 'failed'])->sum('amount_minor');
            if ($committed + $otherObligations + (int) $refund->amount_minor > (int) $attempt->amount_received_minor
                || strtoupper((string) $attempt->amount_received_currency) !== strtoupper((string) $refund->currency)
                || ! $attempt->stripe_payment_intent_id) {
                $refund->failure_code = 'refund_exceeds_received_amount_or_currency_mismatch';
                $refund->next_retry_at = null;
                $refund->save();
                $booking->financial_status = EmptyLegFinancialStatus::ReviewRequired;
                $booking->save();
                EmptyLegFinancialException::query()->updateOrCreate(
                    ['payment_attempt_id' => $attempt->id, 'exception_type' => 'refund_amount_exceeded'],
                    ['booking_id' => $booking->id, 'stripe_payment_intent_id' => $attempt->stripe_payment_intent_id,
                        'status' => 'open', 'amount_minor' => (int) $refund->amount_minor, 'currency' => $refund->currency,
                        'code' => 'refund_exceeds_unrefunded_received_amount'],
                );

                return null;
            }

            $refund->retry_count = (int) $refund->retry_count + 1;
            $refund->next_retry_at = null;
            $refund->status = 'processing';
            $refund->save();

            return $refund->fresh(['attempt', 'booking']);
        }, 3);
        if (! $refund) {
            $failed = EmptyLegRefund::query()->find($refundId);
            if ($failed?->status->value === 'failed') {
                app(EmptyLegCancellationService::class)->markRefundFailure((int) $failed->id, $failed->failure_code);
            }
            return;
        }

        try {
            // A response may have been lost after Stripe accepted the request. Search by immutable metadata first.
            $mode = (string) $refund->attempt->stripe_mode;
            $stripeRefund = $refund->stripe_refund_id
                ? $this->gateway->retrieveRefund($refund->stripe_refund_id, $mode)
                : $this->gateway->findRefund((string) $refund->attempt->stripe_payment_intent_id, (string) $refund->uuid, $mode);
            if (! $stripeRefund) {
                $ageSeconds = now('UTC')->diffInSeconds($refund->requested_at, true);
                if ($ageSeconds >= 23 * 60 * 60) {
                    $this->recordUnresolved($refund, 'stripe_refund_idempotency_window_expired');

                    return;
                }
                $stripeRefund = $this->gateway->createRefund([
                    'payment_intent' => (string) $refund->attempt->stripe_payment_intent_id,
                    'amount' => (int) $refund->amount_minor,
                    'metadata' => ['domain' => 'empty_leg', 'booking_id' => (string) $refund->booking_id,
                        'payment_attempt_id' => (string) $refund->attempt->uuid, 'empty_leg_refund_id' => (string) $refund->uuid,
                        'payment_mode' => $mode, 'financial_scope' => $mode],
                ], (string) $refund->stripe_idempotency_key, $mode);
            }
            $this->webhooks->applyRefund($stripeRefund, null, 'refund.create_response', 'refund_processor', null, $mode === 'live');
        } catch (Throwable $exception) {
            $uncertain = $exception instanceof ApiConnectionException
                || ($exception instanceof ApiErrorException && ($exception->getHttpStatus() ?? 0) >= 500);
            $row = EmptyLegRefund::query()->find($refundId);
            if ($row && $row->status->value !== 'succeeded') {
                $row->status = $uncertain ? 'processing' : 'failed';
                $row->next_retry_at = $uncertain ? null : now('UTC')->addMinutes(min(1440, 2 ** min(10, (int) $row->retry_count)));
                $row->failure_code = method_exists($exception, 'getStripeCode')
                    ? Str::limit((string) ($exception->getStripeCode() ?: 'stripe_refund_failed'), 80, '')
                    : 'stripe_refund_failed';
                $row->save();
                if (! $uncertain) {
                    app(EmptyLegCancellationService::class)->markRefundFailure((int) $row->id, $row->failure_code);
                }
            }
        }
    }

    private function recordUnresolved(EmptyLegRefund $refund, string $code): void
    {
        DB::transaction(function () use ($refund, $code) {
            $booking = EmptyLegBooking::query()->lockForUpdate()->find($refund->booking_id);
            $row = EmptyLegRefund::query()->whereKey($refund->id)->lockForUpdate()->first();
            if (! $booking || ! $row) {
                return;
            }
            $row->status = 'processing';
            $row->failure_code = $code;
            $row->save();
            $booking->financial_status = EmptyLegFinancialStatus::ReviewRequired;
            $booking->save();
            EmptyLegFinancialException::query()->updateOrCreate(
                ['payment_attempt_id' => $row->payment_attempt_id, 'exception_type' => 'refund_reconciliation'],
                ['booking_id' => $booking->id, 'stripe_payment_intent_id' => $row->attempt->stripe_payment_intent_id,
                    'status' => 'open', 'amount_minor' => $row->amount_minor, 'currency' => $row->currency, 'code' => $code],
            );
        });
    }
}
