<?php

namespace App\Servicios\Pagos;

use App\Modelos\CharterRefund;
use App\Modelos\Pago;
use App\Modelos\Reserva;
use App\Servicios\Administracion\AdminAuditServicio;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class CharterManualRefundService
{
    public function refund(Pago $payment, int $adminId, int $amountMinor, string $reason, string $reference,
        string $idempotencyKey, UploadedFile $evidence): CharterRefund
    {
        abort_unless(config('charter_payments.manual_refunds_enabled'), 503, 'charter_manual_refunds_disabled');
        $idemHash = hash('sha256', $adminId.'|'.$idempotencyKey);
        $referenceHash = hash('sha256', mb_strtolower(trim($reference)));
        $evidenceHash = hash_file('sha256', $evidence->getRealPath());
        $storedPath = null;
        try {
            $refund = DB::transaction(function () use ($payment, $adminId, $amountMinor, $reason, $reference,
                $idemHash, $referenceHash, $evidenceHash, $evidence, &$storedPath) {
                $existing = CharterRefund::query()->where('idempotency_key_hash', $idemHash)->first();
                if ($existing) {
                    abort_unless((int) $existing->payment_id === (int) $payment->id && (int) $existing->amount_minor === $amountMinor
                        && $existing->manual_reference_hash === $referenceHash && trim((string) $existing->reason) === trim($reason),
                        409, 'manual_refund_idempotency_payload_conflict');
                    return $existing;
                }
                $locked = Pago::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
                $existing = CharterRefund::query()->where('idempotency_key_hash', $idemHash)->first();
                if ($existing) {
                    abort_unless((int) $existing->payment_id === (int) $payment->id && (int) $existing->amount_minor === $amountMinor
                        && $existing->manual_reference_hash === $referenceHash && trim((string) $existing->reason) === trim($reason),
                        409, 'manual_refund_idempotency_payload_conflict');
                    return $existing;
                }
                abort_unless($locked->provider === 'manual' && $locked->payment_type === 'reservation'
                    && $locked->status === 'paid' && $locked->reservation_id, 422, 'manual_refund_requires_verified_manual_payment');
                abort_if(DB::table('charter_payment_exceptions')->where('reservation_id', $locked->reservation_id)
                    ->where('status', 'open')->exists(), 409, 'manual_refund_reservation_requires_reconciliation');
                $currency = strtoupper((string) $locked->currency);
                $originalMinor = $this->decimalToMinor($locked->getRawOriginal('amount'));
                abort_unless($originalMinor !== null && preg_match('/^[A-Z]{3}$/', $currency) === 1,
                    422, 'manual_refund_source_amount_or_currency_invalid');
                $reservation = Reserva::query()->whereKey($locked->reservation_id)->lockForUpdate()->firstOrFail();
                abort_if(CharterRefund::query()->where('provider', 'manual')->where('manual_reference_hash', $referenceHash)
                    ->whereIn('status', ['processing', 'succeeded'])->exists(), 409, 'manual_refund_reference_already_used');
                $rows = CharterRefund::query()->where('payment_id', $locked->id)->lockForUpdate()->get(['amount_minor', 'status', 'provider', 'manual_reference_hash']);
                abort_if($rows->contains(fn ($row) => $row->provider === 'manual' && $row->manual_reference_hash === $referenceHash
                    && in_array($row->status, ['processing', 'succeeded'], true)), 409, 'manual_refund_reference_already_used');
                $reserved = (int) $rows->whereIn('status', ['processing', 'succeeded'])->sum('amount_minor');
                abort_if($amountMinor < 1 || $amountMinor > $originalMinor - $reserved, 422, 'refund_amount_exceeds_available');
                $filename = $evidenceHash.'.'.strtolower($evidence->guessExtension() ?: 'bin');
                $storedPath = 'charter-refunds/manual/'.$reservation->id.'/'.$filename;
                if (! Storage::disk('charter_private')->putFileAs('charter-refunds/manual/'.$reservation->id, $evidence, $filename)) {
                    throw new \RuntimeException('manual_refund_evidence_storage_failed');
                }
                $refund = CharterRefund::query()->create([
                    'payment_id' => $locked->id, 'reservation_id' => $reservation->id, 'requested_by' => $adminId,
                    'provider' => 'manual', 'amount_minor' => $amountMinor, 'currency' => $currency,
                    'status' => 'succeeded', 'reason' => trim($reason), 'manual_reference_encrypted' => trim($reference),
                    'manual_reference_hash' => $referenceHash, 'evidence_disk' => 'charter_private', 'evidence_path' => $storedPath,
                    'evidence_sha256' => $evidenceHash, 'idempotency_key_hash' => $idemHash,
                    'provider_evidence' => ['provider' => 'manual', 'verified_by_admin_id' => $adminId,
                        'evidence_sha256' => $evidenceHash, 'verification_basis' => 'administrator_reviewed_external_refund'],
                    'confirmed_at' => now(),
                ]);
                app(AdminAuditServicio::class)->record(actor: \App\Modelos\Usuario::query()->find($adminId),
                    action: 'charter_manual_refund_recorded', module: 'reservation_payments', entity: 'charter_refund',
                    entityId: $refund->id, after: ['reservation_id' => $reservation->id, 'payment_id' => $locked->id,
                        'refund_id' => $refund->id, 'amount_minor' => $amountMinor, 'currency' => $currency,
                        'evidence_sha256' => $evidenceHash, 'reference_hash' => $referenceHash],
                    result: 'administrator_evidence_reviewed', description: 'Devolución manual Charter registrada con evidencia privada.');
                return $refund;
            }, 3);
        } catch (Throwable $e) {
            if ($storedPath) Storage::disk('charter_private')->delete($storedPath);
            throw $e;
        }
        if ($storedPath && (int) $refund->requested_by !== $adminId) Storage::disk('charter_private')->delete($storedPath);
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
