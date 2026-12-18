<?php

namespace App\Servicios\Pagos;

use App\Exceptions\CharterManualEvidenceStorageException;
use App\Modelos\CharterManualPaymentReceipt;
use App\Modelos\CharterPaymentOperation;
use App\Modelos\ContratoReserva;
use App\Modelos\Pago;
use App\Modelos\Reserva;
use App\Modelos\SolicitudVuelo;
use App\Servicios\Aeronaves\AircraftAvailabilityService;
use App\Servicios\Reservas\CommercialSnapshotService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class CharterManualPaymentService
{
    public function register(Reserva $reservation, int $adminId, array $input, string $idempotencyKey, ?UploadedFile $evidence): array
    {
        $amountMinor = $this->toMinorUnits((string) ($input['amount_received'] ?? ''));
        if ($amountMinor === null || $amountMinor <= 0) {
            throw new \InvalidArgumentException('amount_received debe ser un importe positivo con hasta dos decimales.');
        }

        $reference = trim((string) ($input['reference'] ?? ''));
        $method = strtolower(trim((string) ($input['method'] ?? '')));
        $institution = trim((string) ($input['institution'] ?? ''));
        $currency = strtoupper(trim((string) ($input['currency'] ?? '')));
        $receivedAt = $input['received_at'] ?? now();
        $referenceHash = $reference === '' ? null : hash_hmac('sha256', $method.'|'.mb_strtolower($institution).'|'.mb_strtolower($reference), (string) config('app.key'));
        $evidenceHash = $evidence ? hash_file('sha256', $evidence->getRealPath()) : null;

        $payloadHash = hash('sha256', json_encode([
            'reservation' => $reservation->id, 'method' => $method, 'institution' => $institution,
            'reference_hash' => $referenceHash, 'amount_minor' => $amountMinor, 'currency' => $currency,
            'received_at' => (string) $receivedAt, 'evidence_sha256' => $evidenceHash,
            'notes' => (string) ($input['notes'] ?? ''),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $keyHash = hash('sha256', $idempotencyKey);

        $stored = null;
        if ($evidence) {
            $mime = $evidence->getMimeType();
            $extensions = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];
            if (! isset($extensions[$mime])) {
                throw new \InvalidArgumentException('El comprobante debe ser PDF, JPG o PNG válido.');
            }
            $path = 'charter/manual-payment-evidence/'.$reservation->id.'/'.$evidenceHash.'.'.$extensions[$mime];
            try {
                $stored = Storage::disk('charter_private')->put($path, file_get_contents($evidence->getRealPath()));
            } catch (Throwable) {
                $stored = false;
            }
            if ($stored !== true && $stored !== $path) {
                throw new CharterManualEvidenceStorageException('No fue posible guardar el comprobante en almacenamiento privado.');
            }
        }

        return DB::transaction(function () use ($reservation, $adminId, $input, $idempotencyKey, $evidence, $amountMinor, $reference, $method, $institution, $currency, $receivedAt, $referenceHash, $evidenceHash, $payloadHash, $keyHash) {
            // Charter lock order: reservation -> payment operations -> payments -> flight request -> contract.
            $locked = Reserva::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            $operations = CharterPaymentOperation::query()->where('reservation_id', $locked->id)->orderBy('generation')->lockForUpdate()->get();
            $payments = Pago::query()->where('reservation_id', $locked->id)->orderBy('id')->lockForUpdate()->get();
            $flight = SolicitudVuelo::query()->whereKey($locked->flight_request_id)->lockForUpdate()->first();
            $previousState = ['reservation_status' => (string) $locked->status,
                'payment_status' => (string) ($payments->sortByDesc('id')->first()?->status ?? 'unpaid'),
                'flight_status' => (string) ($flight?->status ?? 'missing')];
            $contract = ContratoReserva::query()->where('reservation_id', $locked->id)->lockForUpdate()->first();

            $prior = CharterManualPaymentReceipt::query()->where('created_by', $adminId)->where('idempotency_key_hash', $keyHash)->lockForUpdate()->first();
            if ($prior) {
                if (hash_equals((string) $prior->payload_hash, $payloadHash)) {
                    return ['receipt' => $prior, 'payment' => $prior->payment_id ? Pago::find($prior->payment_id) : null, 'outcome' => $prior->status, 'idempotent' => true];
                }
                $conflictKey = hash('sha256', $keyHash.'|conflict|'.$payloadHash);
                $conflictReceipt = CharterManualPaymentReceipt::query()->where('created_by', $adminId)->where('idempotency_key_hash', $conflictKey)->first();
                if (! $conflictReceipt) {
                    $conflictReceipt = CharterManualPaymentReceipt::query()->create([
                        'reservation_id' => $locked->id, 'flight_request_id' => $flight?->id ?? $locked->flight_request_id,
                        'created_by' => $adminId, 'method' => $method, 'institution' => $institution ?: null,
                        'reference_encrypted' => $reference ?: null, 'reference_hash' => $referenceHash,
                        'amount_minor' => $amountMinor, 'currency' => substr($currency ?: 'USD', 0, 3), 'received_at' => $receivedAt,
                        'status' => 'review_required', 'review_code' => 'charter_manual_idempotency_payload_conflict',
                        'evidence_disk' => $evidence ? 'charter_private' : null,
                        'evidence_path' => $evidence ? 'charter/manual-payment-evidence/'.$locked->id.'/'.$evidenceHash.'.'.match ($evidence->getMimeType()) {'application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', default => 'bin'} : null,
                        'evidence_mime' => $evidence?->getMimeType(), 'evidence_size' => $evidence?->getSize(), 'evidence_sha256' => $evidenceHash,
                        'notes' => $input['notes'] ?? null, 'idempotency_key_hash' => $conflictKey, 'payload_hash' => $payloadHash,
                    ]);
                    $this->exception($conflictReceipt, 'charter_manual_idempotency_payload_conflict', ['original_receipt_id' => $prior->id, 'result' => 'blocked']);
                    $this->audit($conflictReceipt, $adminId, null, 'review_required', $previousState, $previousState);
                }
                return ['receipt' => $conflictReceipt, 'payment' => null, 'outcome' => 'review_required', 'idempotent' => false, 'conflict' => 'IDEMPOTENCY_KEY_REUSED'];
            }

            $receipt = CharterManualPaymentReceipt::query()->create([
                'reservation_id' => $locked->id, 'flight_request_id' => $flight?->id ?? $locked->flight_request_id,
                'created_by' => $adminId, 'method' => $method, 'institution' => $institution ?: null,
                'reference_encrypted' => $reference ?: null, 'reference_hash' => $referenceHash,
                'amount_minor' => $amountMinor, 'currency' => substr($currency ?: 'USD', 0, 3),
                'received_at' => $receivedAt, 'status' => 'review_required',
                'evidence_disk' => $evidence ? 'charter_private' : null,
                'evidence_path' => $evidence ? 'charter/manual-payment-evidence/'.$locked->id.'/'.$evidenceHash.'.'.match ($evidence->getMimeType()) {'application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', default => 'bin'} : null,
                'evidence_mime' => $evidence?->getMimeType(), 'evidence_size' => $evidence?->getSize(),
                'evidence_sha256' => $evidenceHash, 'notes' => $input['notes'] ?? null,
                'idempotency_key_hash' => $keyHash, 'payload_hash' => $payloadHash,
            ]);

            $issues = [];
            if (! $evidence) $issues[] = 'charter_manual_receipt_evidence_missing';
            if (! in_array($method, config('charter_payments.manual_methods', []), true)) $issues[] = 'charter_manual_method_not_allowed';
            if (in_array($method, ['bank_transfer', 'wire_transfer', 'cashier_check'], true) && $institution === '') $issues[] = 'charter_manual_institution_missing';
            if ($reference === '') $issues[] = 'charter_manual_reference_missing';
            if (! $flight || (int) $flight->client_id !== (int) $locked->client_id) $issues[] = 'charter_manual_client_mismatch';
            $reservationStatus = strtolower((string) $locked->status);
            $requestStatus = strtolower((string) $flight?->status);
            if (in_array($reservationStatus, ['cancelled', 'canceled', 'expired', 'completed', 'complete'] , true)
                || in_array($requestStatus, ['cancelled', 'canceled', 'expired', 'completed', 'complete'], true)) $issues[] = 'charter_manual_payment_after_cancellation';
            if (! in_array($reservationStatus, ['pending_payment', 'paid', 'confirmed'], true)) $issues[] = 'charter_manual_reservation_state_not_payable';
            if (! $contract || strtolower((string) $contract->docusign_status) !== 'completed' || ! $contract->completed_at) {
                $issues[] = 'charter_manual_contract_not_completed';
            }
            try {
                app(CommercialSnapshotService::class)->assertIntegrity($locked);
                if ($contract) app(CommercialSnapshotService::class)->assertContractMatchesReservation($locked, $contract);
            } catch (Throwable) {
                $issues[] = 'charter_manual_commercial_snapshot_invalid';
            }
            $expectedMinor = $this->toMinorUnits((string) data_get($locked->commercial_snapshot, 'total_amount', ''));
            $expectedCurrency = strtoupper((string) data_get($locked->commercial_snapshot, 'currency', ''));
            if ($expectedMinor === null || $amountMinor !== $expectedMinor) $issues[] = 'charter_manual_amount_mismatch';
            if ($expectedCurrency === '' || $currency !== $expectedCurrency) $issues[] = 'charter_manual_currency_mismatch';
            if ($payments->contains(fn (Pago $p) => strtolower((string) $p->status) === 'paid')) $issues[] = 'charter_manual_obligation_already_paid';
            if ($operations->contains(fn (CharterPaymentOperation $op) => in_array($op->state, ['creating', 'uncertain', 'pending'], true))) $issues[] = 'charter_manual_stripe_operation_active';
            if (DB::table('charter_payment_exceptions')->where('reservation_id', $locked->id)->where('status', 'open')->exists()) $issues[] = 'charter_manual_financial_exception_open';

            foreach ([['reference', $referenceHash], ['evidence', $evidenceHash]] as [$type, $hash]) {
                if (! $hash) continue;
                $claim = DB::table('charter_manual_payment_identity_claims')->where('identity_type', $type)->where('identity_hash', $hash)->first();
                if ($claim) $issues[] = $type === 'reference' ? 'charter_manual_reference_duplicate' : 'charter_manual_evidence_reused';
            }

            if ($issues) {
                $receipt->forceFill(['review_code' => $issues[0]])->save();
                foreach (array_unique($issues) as $code) $this->exception($receipt, $code, ['codes' => array_values(array_unique($issues)), 'amount_minor' => $amountMinor, 'currency' => $currency, 'evidence_sha256' => $evidenceHash]);
                $this->claim($receipt, 'reference', $referenceHash);
                $this->claim($receipt, 'evidence', $evidenceHash);
                $this->audit($receipt, $adminId, null, 'review_required', $previousState, $previousState);
                return ['receipt' => $receipt->fresh(), 'payment' => null, 'outcome' => 'review_required', 'idempotent' => false];
            }

            // Claim identifiers with a database unique key; a concurrent request cannot reuse them.
            foreach ([['reference', $referenceHash], ['evidence', $evidenceHash]] as [$type, $hash]) {
                if (! $hash) continue;
                $inserted = DB::table('charter_manual_payment_identity_claims')->insertOrIgnore([
                    'identity_type' => $type, 'identity_hash' => $hash, 'reservation_id' => $locked->id,
                    'receipt_id' => $receipt->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
                if ($inserted !== 1) {
                    $this->exception($receipt, $type === 'reference' ? 'charter_manual_reference_duplicate' : 'charter_manual_evidence_reused', ['identity_type' => $type]);
                    $receipt->forceFill(['review_code' => 'charter_manual_duplicate_identity'])->save();
                    $this->audit($receipt, $adminId, null, 'review_required', $previousState, $previousState);
                    return ['receipt' => $receipt->fresh(), 'payment' => null, 'outcome' => 'review_required', 'idempotent' => false];
                }
            }

            $payment = Pago::query()->create([
                'user_id' => $locked->client_id, 'reservation_id' => $locked->id, 'flight_request_id' => $flight->id,
                'payment_type' => 'reservation', 'amount' => number_format($amountMinor / 100, 2, '.', ''),
                'currency' => $currency, 'provider' => 'manual', 'transaction_reference' => 'manual-receipt:'.$receipt->id,
                'status' => 'paid', 'paid_at' => now(),
                'gateway_response' => ['method' => $method, 'receipt_id' => $receipt->id, 'confirmation_basis' => 'admin_evidence_not_bank_verified'],
            ]);
            $receipt->forceFill(['payment_id' => $payment->id, 'confirmed_by' => $adminId,
                'status' => 'confirmed', 'confirmed_at' => now(), 'review_code' => null])->save();

            try {
                app(AircraftAvailabilityService::class)->blockAircraftForPaidReservation($locked->fresh(['flightRequest.legs', 'legs']));
                $locked->update(['status' => 'paid']);
                $flight->update(['payment_status' => 'paid', 'payment_method' => $method, 'status' => 'payment_confirmed', 'workflow_status' => 'pago confirmado']);
            } catch (Throwable $e) {
                $locked->update(['status' => 'payment_review_required']);
                $flight->update(['payment_status' => 'paid', 'status' => 'payment_review_required', 'workflow_status' => 'payment_review_required']);
                $this->exception($receipt, 'aircraft_availability_conflict_after_manual_payment', ['message' => mb_substr($e->getMessage(), 0, 500)]);
                $receipt->forceFill(['review_code' => 'aircraft_availability_conflict_after_manual_payment'])->save();
            }
            $currentReservationStatus = (string) $locked->fresh()->status;
            $this->audit($receipt->fresh(), $adminId, $payment->id, $receipt->fresh()->review_code ? 'payment_review_required' : 'success',
                $previousState, ['reservation_status' => $currentReservationStatus, 'payment_status' => 'paid', 'flight_status' => (string) $flight->fresh()->status]);

            return ['receipt' => $receipt->fresh(), 'payment' => $payment->fresh(), 'outcome' => 'confirmed', 'idempotent' => false,
                'financially_covered' => true, 'confirmation_basis' => 'admin_evidence_not_bank_verified'];
        }, 3);
    }

    private function claim(CharterManualPaymentReceipt $receipt, string $type, ?string $hash): void
    {
        if (! $hash) return;
        DB::table('charter_manual_payment_identity_claims')->insertOrIgnore([
            'identity_type' => $type, 'identity_hash' => $hash, 'reservation_id' => $receipt->reservation_id,
            'receipt_id' => $receipt->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function exception(CharterManualPaymentReceipt $receipt, string $code, array $details): void
    {
        $id = 'manual:'.$receipt->id.':'.substr(hash('sha256', $code), 0, 20);
        DB::table('charter_payment_exceptions')->insertOrIgnore([
            'reservation_id' => $receipt->reservation_id, 'flight_request_id' => $receipt->flight_request_id,
            'stripe_payment_intent_id' => $id, 'amount_minor' => $receipt->amount_minor,
            'currency' => substr(strtoupper((string) $receipt->currency ?: 'USD'), 0, 3), 'status' => 'open', 'code' => $code,
            'details' => json_encode(['receipt_id' => $receipt->id] + $details), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function audit(CharterManualPaymentReceipt $receipt, int $adminId, ?int $paymentId, string $result, array $before, array $after): void
    {
        DB::table('audit_logs')->insert([
            'user_id' => $adminId, 'admin_user_id' => $adminId,
            'action' => $result === 'success' ? 'charter_manual_payment_confirmed' : 'charter_manual_payment_review_required',
            'module' => 'charter_payments', 'description' => 'Administrador registró un pago manual Charter con evidencia o incidencia de revisión.',
            'entity' => 'charter_manual_payment_receipts', 'entity_id' => (string) $receipt->id, 'result' => $result,
            'before' => json_encode($before), 'after' => json_encode($after),
            'metadata' => json_encode(['reservation_id' => $receipt->reservation_id, 'payment_id' => $paymentId,
                'receipt_id' => $receipt->id, 'method' => $receipt->method, 'reference_hash' => $receipt->reference_hash,
                'amount_minor' => $receipt->amount_minor, 'currency' => $receipt->currency, 'evidence_sha256' => $receipt->evidence_sha256]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function toMinorUnits(string $amount): ?int
    {
        $amount = trim($amount);
        if (! preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $amount, $m)) return null;
        if (strlen(ltrim($m[1], '0')) > 10) return null;
        return ((int) $m[1] * 100) + (int) str_pad($m[2] ?? '', 2, '0');
    }
}
