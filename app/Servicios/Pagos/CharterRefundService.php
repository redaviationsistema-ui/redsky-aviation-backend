<?php

namespace App\Servicios\Pagos;

use App\Modelos\CharterRefund;
use App\Modelos\Pago;
use App\Modelos\Reserva;
use App\Servicios\Administracion\AdminAuditServicio;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\QueryException;
use Throwable;

class CharterRefundService
{
    public function __construct(private readonly CharterStripeRefundGateway $stripe) {}

    public function request(Pago $payment, int $adminId, int $amountMinor, string $reason, string $idempotencyKey): CharterRefund
    {
        if (! config('charter_payments.refunds_enabled')) abort(503, 'charter_refunds_disabled');
        abort_unless(in_array($payment->stripe_mode, ['test', 'live'], true)
            && $payment->livemode === ($payment->stripe_mode === 'live'), 409, 'charter_refund_payment_scope_unverified');
        $mode = (string) $payment->stripe_mode;
        $idemHash = hash('sha256', $adminId.'|'.$idempotencyKey);
        try {
        $refund = DB::transaction(function () use ($payment, $adminId, $amountMinor, $reason, $idemHash, $mode) {
            $existing = CharterRefund::query()->where('idempotency_key_hash', $idemHash)->first();
            if ($existing) {
                abort_unless((int) $existing->payment_id === (int) $payment->id && (int) $existing->amount_minor === $amountMinor
                    && strtoupper((string) $existing->currency) === strtoupper((string) $payment->currency)
                    && trim((string) $existing->reason) === trim($reason), 409, 'refund_idempotency_payload_conflict');
                return $existing;
            }
            $lockedPayment = Pago::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $existing = CharterRefund::query()->where('idempotency_key_hash', $idemHash)->first();
            if ($existing) {
                abort_unless((int) $existing->payment_id === (int) $lockedPayment->id
                    && (int) $existing->amount_minor === $amountMinor && trim((string) $existing->reason) === trim($reason),
                    409, 'refund_idempotency_payload_conflict');
                return $existing;
            }
            abort_unless($lockedPayment->provider === 'stripe' && $lockedPayment->payment_type === 'reservation'
                && $lockedPayment->status === 'paid' && $lockedPayment->stripe_payment_intent_id
                && $lockedPayment->stripe_mode === $mode && $lockedPayment->livemode === ($mode === 'live'), 422, 'refund_source_not_verified');
            abort_if(Pago::query()->where('provider', 'stripe')->where('payment_type', 'reservation')
                ->where('stripe_payment_intent_id', $lockedPayment->stripe_payment_intent_id)->count() !== 1,
                409, 'refund_source_identity_ambiguous');
            abort_if(DB::table('charter_payment_exceptions')->where('stripe_payment_intent_id', $lockedPayment->stripe_payment_intent_id)
                ->where('status', 'open')->exists(), 409, 'refund_source_requires_reconciliation');
            $reservation = Reserva::query()->whereKey($lockedPayment->reservation_id)->lockForUpdate()->firstOrFail();
            $originalMinor = $this->decimalToMinor($lockedPayment->getRawOriginal('amount'));
            $currency = strtoupper((string) $lockedPayment->currency);
            abort_unless($originalMinor !== null && preg_match('/^[A-Z]{3}$/', $currency) === 1,
                422, 'refund_source_amount_or_currency_invalid');
            $localRefunds = CharterRefund::query()->where('payment_id', $lockedPayment->id)->lockForUpdate()->get(['amount_minor', 'status']);
            $completedLocal = (int) $localRefunds->where('status', 'succeeded')->sum('amount_minor');
            $processingLocal = (int) $localRefunds->where('status', 'processing')->sum('amount_minor');
            abort_if($processingLocal > 0, 409, 'refund_already_processing_for_payment');
            $historical = (int) data_get($lockedPayment->gateway_response, 'stripe_refund_evidence.amount_minor', 0);
            $reserved = max($completedLocal, $historical) + $processingLocal;
            abort_if($amountMinor < 1 || $amountMinor > $originalMinor - $reserved, 422, 'refund_amount_exceeds_available');
            return CharterRefund::query()->create([
                'payment_id' => $lockedPayment->id, 'reservation_id' => $reservation->id,
                'requested_by' => $adminId, 'amount_minor' => $amountMinor,
                'currency' => strtoupper((string) $lockedPayment->currency), 'reason' => $reason,
                'status' => 'processing', 'idempotency_key_hash' => $idemHash,
                'stripe_mode' => $mode, 'livemode' => $mode === 'live',
            ]);
        });
        } catch (QueryException $exception) {
            $refund = CharterRefund::query()->where('idempotency_key_hash', $idemHash)->first();
            if (! $refund) throw $exception;
            abort_unless((int) $refund->payment_id === (int) $payment->id && (int) $refund->amount_minor === $amountMinor
                && trim((string) $refund->reason) === trim($reason), 409, 'refund_idempotency_payload_conflict');
        }
        if ($refund->provider_evidence !== null || $refund->status !== 'processing') return $refund;

        try {
            $payment = Pago::query()->findOrFail($refund->payment_id);
            $stripeRefund = $this->stripe->createRefund([
                'payment_intent' => $payment->stripe_payment_intent_id,
                'amount' => $refund->amount_minor,
                'metadata' => ['charter_refund_id' => (string) $refund->id, 'reservation_id' => (string) $refund->reservation_id,
                    'financial_product' => 'charter_reservation', 'payment_mode' => (string) $refund->stripe_mode],
            ], 'charter-refund-'.$refund->id.'-'.$refund->idempotency_key_hash, (string) $refund->stripe_mode);
            abort_unless(($stripeRefund->livemode ?? null) === $refund->livemode
                && (int) ($stripeRefund->amount ?? 0) === (int) $refund->amount_minor
                && strtoupper((string) ($stripeRefund->currency ?? '')) === strtoupper((string) $refund->currency)
                && (string) data_get($stripeRefund, 'metadata.charter_refund_id') === (string) $refund->id
                && (string) data_get($stripeRefund, 'metadata.payment_mode') === (string) $refund->stripe_mode,
                409, 'charter_refund_provider_response_mismatch');
            $status = match ((string) ($stripeRefund->status ?? '')) {
                'succeeded' => 'succeeded', 'failed', 'canceled' => 'failed', default => 'processing',
            };
            $refund->forceFill([
                'stripe_refund_id' => $stripeRefund->id ?? null, 'status' => $status,
                'provider_evidence' => ['provider' => 'stripe', 'status' => $stripeRefund->status ?? 'unknown',
                    'amount' => (int) ($stripeRefund->amount ?? 0), 'currency' => strtoupper((string) ($stripeRefund->currency ?? '')),
                    'failure_reason' => $stripeRefund->failure_reason ?? null],
                'confirmed_at' => $status === 'succeeded' ? now() : null,
            ])->save();
        } catch (Throwable $e) {
            // A timeout is uncertain. Keep the reserved amount and stable Stripe key for safe recovery.
            report($e);
        }
        app(AdminAuditServicio::class)->record(
            actor: \App\Modelos\Usuario::query()->find($adminId), action: 'charter_refund_requested',
            module: 'reservation_payments', entity: 'charter_refund', entityId: $refund->id,
            after: ['reservation_id' => $refund->reservation_id, 'payment_id' => $refund->payment_id,
                'amount_minor' => $refund->amount_minor, 'currency' => $refund->currency, 'status' => $refund->status],
            result: $refund->status, description: 'Solicitud administrativa de reembolso Charter.',
        );
        return $refund->fresh();
    }

    private function decimalToMinor(mixed $value): ?int
    {
        $value = trim((string) $value);
        if (! preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $value, $matches)) return null;
        $whole = (int) $matches[1];
        if ($whole > intdiv(PHP_INT_MAX, 100)) return null;
        return $whole * 100 + (int) str_pad($matches[2] ?? '', 2, '0');
    }
}
