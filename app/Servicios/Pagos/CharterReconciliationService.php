<?php

namespace App\Servicios\Pagos;

use App\Modelos\CharterRefund;
use App\Modelos\Pago;
use App\Modelos\Usuario;
use App\Servicios\Administracion\AdminAuditServicio;
use Illuminate\Support\Facades\DB;
use Throwable;

class CharterReconciliationService
{
    public function __construct(private readonly CharterStripeRefundGateway $stripe) {}

    public function resolveStripeException(int $exceptionId, Usuario $admin, string $reason): array
    {
        if (! config('charter_payments.reconciliation_enabled')) abort(503, 'charter_reconciliation_disabled');
        return DB::transaction(function () use ($exceptionId, $admin, $reason) {
        $exception = DB::table('charter_payment_exceptions')->where('id', $exceptionId)->lockForUpdate()->first();
        abort_unless($exception, 404);
        $storedLivemode = $exception->livemode === null
            ? null : filter_var($exception->livemode, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        abort_unless(in_array($exception->stripe_mode, ['test', 'live'], true)
            && $storedLivemode === ($exception->stripe_mode === 'live'), 409, 'charter_exception_scope_unverified');
        if ($exception->status !== 'open') return ['idempotent' => true, 'status' => $exception->status];
        abort_unless(in_array($exception->code, [
            'charter_webhook_identity_unresolved', 'charter_webhook_invalid_metadata',
            'charter_webhook_amount_or_currency_mismatch', 'charter_payment_operation_identity_unresolved',
        ], true), 422, 'exception_code_requires_specialized_reconciliation');
        $intentId = (string) $exception->stripe_payment_intent_id;
        abort_unless(preg_match('/^pi_[A-Za-z0-9]+$/', $intentId) === 1, 422, 'exception_has_no_retrievable_payment_intent');
        try { $intent = $this->stripe->retrievePaymentIntent($intentId, (string) $exception->stripe_mode); }
        catch (Throwable $e) { report($e); abort(503, 'stripe_evidence_unavailable_exception_remains_open'); }
        $metadata = $intent->metadata ?? null;
        abort_unless(($intent->livemode ?? null) === $storedLivemode
            && (string) ($metadata->financial_product ?? '') === 'charter_reservation'
            && (string) ($metadata->payment_mode ?? '') === (string) $exception->stripe_mode,
            409, 'charter_reconciliation_scope_mismatch');
        $currency = strtoupper((string) ($intent->currency ?? ''));
        $amountReceived = (int) ($intent->amount_received ?? 0);
        $exceptionAmount = (int) $exception->amount_minor;
        $exceptionCurrency = strtoupper((string) $exception->currency);
        $payment = Pago::query()->where('provider', 'stripe')->where('payment_type', 'reservation')
            ->where('stripe_payment_intent_id', $intentId)->where('stripe_mode', $exception->stripe_mode)
            ->where('livemode', $exception->livemode)->first();
        $outcome = null;
        if (($intent->status ?? null) === 'succeeded' && $amountReceived === $exceptionAmount
            && $currency === $exceptionCurrency && $payment
            && in_array($payment->status, ['paid', 'refunded'], true)
            && $this->decimalToMinor($payment->getRawOriginal('amount')) === $amountReceived
            && strtoupper((string) $payment->currency) === $currency) {
            $outcome = 'verified_stripe_capture_matches_local_payment';
        } elseif (($intent->status ?? null) === 'canceled' && $amountReceived === 0
            && ! $payment && ! CharterRefund::query()->where('reservation_id', $exception->reservation_id)->whereIn('status', ['processing', 'succeeded'])->exists()) {
            $outcome = 'verified_stripe_intent_canceled_without_capture';
        }
        abort_unless($outcome, 422, 'stripe_evidence_does_not_safely_resolve_exception');
        $details = json_decode((string) $exception->details, true) ?: [];
        if (! is_array($details)) $details = json_decode((string) $details, true) ?: [];
        $resolution = ['administrator_id' => (int) $admin->id, 'resolved_at' => now()->toIso8601String(),
            'reason' => $reason, 'evidence' => ['source' => 'stripe_payment_intent_retrieval', 'payment_intent_id' => $intentId,
                'status' => (string) $intent->status, 'amount_received_minor' => $amountReceived, 'currency' => $currency],
            'previous_status' => 'open', 'new_status' => 'resolved', 'outcome' => $outcome];
        DB::table('charter_payment_exceptions')->where('id', $exceptionId)->update([
            'status' => 'resolved', 'resolved_at' => now(), 'details' => json_encode([...$details, 'resolution' => $resolution], JSON_INVALID_UTF8_SUBSTITUTE), 'updated_at' => now(),
        ]);
        app(AdminAuditServicio::class)->record(actor: $admin, action: 'charter_financial_exception_resolved',
            module: 'reservation_payments', entity: 'charter_payment_exception', entityId: $exceptionId,
            before: ['status' => 'open', 'code' => $exception->code], after: $resolution,
            result: 'resolved', description: 'Excepción conciliada con evidencia Stripe verificable.');
        return ['idempotent' => false, 'status' => 'resolved', 'resolution' => $resolution];
        }, 3);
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
