<?php

namespace App\Servicios\Contratos;

use App\Modelos\CharterPaymentOperation;
use App\Modelos\ContratoReserva;
use App\Modelos\Pago;
use App\Modelos\Reserva;
use App\Modelos\SolicitudVuelo;
use App\Modelos\Usuario;
use App\Servicios\Reservas\CommercialSnapshotService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class ContratoReservaServicio
{
    public function __construct(private readonly CommercialSnapshotService $commercialSnapshotService) {}

    public function registrarFirma(
        Reserva $reservation,
        ContratoReserva $contract,
        ?Usuario $actor = null,
        array $termsSnapshot = [],
        ?string $signedPdfPath = null,
        ?string $docusignStatus = null,
        ?string $expectedEnvelopeId = null,
    ): ?Pago {
        if (strtolower(trim((string) $docusignStatus)) !== 'completed') {
            throw new RuntimeException('DocuSign debe confirmar el envelope en estado completed.');
        }

        return DB::transaction(function () use ($reservation, $contract, $actor, $termsSnapshot, $signedPdfPath, $docusignStatus, $expectedEnvelopeId) {
            // Match A.2 lock order: reservation, operations, payments, request, contract.
            $lockedReservation = Reserva::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            $operations = CharterPaymentOperation::query()->where('reservation_id', $lockedReservation->id)
                ->orderBy('generation')->lockForUpdate()->get();
            $payments = Pago::query()->where('reservation_id', $lockedReservation->id)->orderBy('id')
                ->lockForUpdate()->get();
            $flight = $lockedReservation->flight_request_id
                ? SolicitudVuelo::query()->whereKey($lockedReservation->flight_request_id)->lockForUpdate()->first()
                : null;
            $lockedContract = ContratoReserva::query()->whereKey($contract->id)->lockForUpdate()->firstOrFail();

            if ((int) $lockedContract->reservation_id !== (int) $lockedReservation->id
                || blank($lockedContract->docusign_envelope_id)
                || blank($expectedEnvelopeId)
                || ! hash_equals((string) $lockedContract->docusign_envelope_id, (string) $expectedEnvelopeId)) {
                $this->recordException($lockedReservation, $flight, $lockedContract, 'contract_envelope_identity_mismatch', [
                    'expected_envelope_id' => $expectedEnvelopeId,
                    'stored_envelope_id' => $lockedContract->docusign_envelope_id,
                ]);
                $this->audit($actor, $lockedContract, 'docusign_contract_identity_rejected', 'El envelope completado no coincide con el contrato persistido.', 'rejected');

                return $this->latestPayment($payments);
            }

            $wasCompleted = $lockedContract->completed_at !== null
                || strtolower((string) $lockedContract->docusign_status) === 'completed';
            $signedPdfWasMissing = blank($lockedContract->signed_pdf_path);
            $storedTerms = is_array($lockedContract->terms_snapshot) ? $lockedContract->terms_snapshot : [];
            $incomingDocusignEvidence = is_array($termsSnapshot['docusign'] ?? null) ? $termsSnapshot['docusign'] : [];
            $signedAt = $this->verifiedCompletionTime($incomingDocusignEvidence['completed_at'] ?? null);
            $storedTerms['docusign'] = [
                ...((array) ($storedTerms['docusign'] ?? [])),
                ...$incomingDocusignEvidence,
                'status' => 'completed',
                'envelope_id' => (string) $lockedContract->docusign_envelope_id,
                'signed_pdf_available' => filled($lockedContract->signed_pdf_path) || filled($signedPdfPath),
                'signed_pdf_status' => (filled($lockedContract->signed_pdf_path) || filled($signedPdfPath))
                    ? 'available' : 'pending_retrieval',
                'completed_at' => $signedAt->toIso8601String(),
            ];

            $contractUpdates = [
                'status' => 'completed',
                'docusign_status' => 'completed',
                'signed_by_user_id' => $lockedContract->signed_by_user_id ?: $actor?->id,
                'signed_at' => $lockedContract->signed_at ?: $signedAt,
                'completed_at' => $lockedContract->completed_at ?: $signedAt,
                'terms_snapshot' => $storedTerms,
            ];
            if (blank($lockedContract->signed_pdf_path) && filled($signedPdfPath)) {
                $contractUpdates['signed_pdf_path'] = $signedPdfPath;
            } elseif (filled($lockedContract->signed_pdf_path) && filled($signedPdfPath)
                && ! hash_equals((string) $lockedContract->signed_pdf_path, (string) $signedPdfPath)) {
                $this->audit($actor, $lockedContract, 'docusign_signed_pdf_replacement_rejected',
                    'Se conservó el PDF firmado existente ante un intento de reemplazo.', 'review_required', [
                        'existing_path' => $lockedContract->signed_pdf_path,
                        'incoming_path' => $signedPdfPath,
                    ]);
            }

            $lockedContract->forceFill($contractUpdates)->save();
            if ($wasCompleted) {
                if ($signedPdfWasMissing && filled($signedPdfPath)) {
                    $this->audit($actor, $lockedContract, 'docusign_signed_pdf_recovered',
                        'El PDF firmado se recuperó después de haberse registrado la firma.', 'recovered', [
                            'signed_pdf_path' => $lockedContract->signed_pdf_path,
                            'retrieval_attempts' => data_get($storedTerms, 'docusign.signed_pdf_retrieval_attempts'),
                            'last_failure_code' => data_get($storedTerms, 'docusign.signed_pdf_last_failure_code'),
                        ]);
                }
                $this->audit($actor, $lockedContract, 'docusign_completed_duplicate',
                    'Se recibió nuevamente la confirmación de firma; se preservaron el contrato y el estado financiero.', 'duplicate');

                return $this->latestPayment($payments);
            }

            $snapshotIntegrityError = null;
            try {
                $this->commercialSnapshotService->assertContractMatchesReservation($lockedReservation, $lockedContract);
            } catch (Throwable $exception) {
                $snapshotIntegrityError = $exception->getMessage();
            }
            if ($snapshotIntegrityError !== null) {
                $this->recordException($lockedReservation, $flight, $lockedContract, 'contract_commercial_snapshot_mismatch', [
                    'error' => $snapshotIntegrityError,
                    'commercial_snapshot_hash' => $lockedReservation->commercial_snapshot_hash,
                    'contract_snapshot_hash' => $storedTerms['commercial_snapshot_hash'] ?? null,
                ]);
            }

            $existingException = DB::table('charter_payment_exceptions')->where('reservation_id', $lockedReservation->id)
                ->where('status', 'open')->exists();
            $paidPayment = $payments->first(fn (Pago $payment) => strtolower((string) $payment->status) === 'paid');
            $activeOrHistoricalOperation = $operations->sortByDesc('generation')->first();
            $pendingPayment = $payments->first(fn (Pago $payment) => in_array(
                strtolower((string) $payment->status), ['pending', 'processing', 'failed'], true
            ));

            if ($paidPayment && ! $this->paidPaymentMatchesObligation($paidPayment, $lockedReservation)) {
                $this->recordException($lockedReservation, $flight, $lockedContract, 'contract_paid_transaction_mismatch', [
                    'payment_id' => $paidPayment->id,
                    'payment_amount' => (string) $paidPayment->amount,
                    'payment_currency' => (string) $paidPayment->currency,
                ]);
                $existingException = true;
            }

            $reservationTerminal = in_array(strtolower((string) $lockedReservation->status), ['cancelled', 'canceled', 'expired'], true);
            $requestTerminal = $flight && in_array(strtolower((string) $flight->status), ['cancelled', 'canceled', 'expired'], true);
            $financiallyBlocked = $snapshotIntegrityError !== null || $existingException || $reservationTerminal || $requestTerminal;

            if (! $financiallyBlocked && ! $paidPayment && ! $activeOrHistoricalOperation && ! $pendingPayment) {
                $pendingPayment = Pago::query()->create([
                    'user_id' => $lockedReservation->client_id,
                    'reservation_id' => $lockedReservation->id,
                    'flight_request_id' => $lockedReservation->flight_request_id,
                    'payment_type' => 'reservation',
                    'amount' => $lockedReservation->commercial_snapshot['total_amount'],
                    'currency' => strtoupper((string) $lockedReservation->commercial_snapshot['currency']),
                    'provider' => 'manual',
                    'status' => 'pending',
                    'transaction_reference' => 'PAY-'.Str::upper(Str::random(10)),
                    'gateway_response' => ['contract_signature_placeholder' => true, 'contract_id' => $lockedContract->id],
                ]);
                $payments->push($pendingPayment);
            }

            if (! $financiallyBlocked && ! $paidPayment && ! $activeOrHistoricalOperation && $flight) {
                $requestWorkflow = strtolower(trim((string) $flight->workflow_status));
                if (! in_array($requestWorkflow, ['payment_confirmed', 'vuelo confirmado', 'flight_confirmed', 'tracking_live', 'completed'], true)
                    && ! in_array(strtolower((string) $flight->payment_status), ['paid', 'bank_confirmed'], true)) {
                    $flight->forceFill([
                        'status' => in_array(strtolower((string) $flight->status), ['cancelled', 'canceled', 'expired'], true)
                            ? $flight->status : 'reserved',
                        'workflow_status' => 'pago pendiente',
                        'payment_status' => $flight->payment_status ?: 'pending',
                    ])->save();
                }
                if (in_array(strtolower((string) $lockedReservation->status), ['pending_payment', 'contract_pending'], true)) {
                    $lockedReservation->forceFill(['status' => 'pending_payment'])->save();
                }
            }

            $result = $financiallyBlocked ? 'financial_review_required'
                : ($paidPayment ? 'payment_already_confirmed'
                    : ($activeOrHistoricalOperation ? 'payment_operation_preserved' : 'payment_authorized'));
            $this->audit($actor, $lockedContract, 'docusign_contract_completed',
                'Laravel verificó y registró el contrato completado por DocuSign.', $result, [
                    'reservation_id' => $lockedReservation->id,
                    'flight_request_id' => $flight?->id,
                    'payment_id' => $paidPayment?->id ?? $pendingPayment?->id,
                    'operation_id' => $activeOrHistoricalOperation?->id,
                    'signed_pdf_available' => filled($lockedContract->signed_pdf_path),
                    'signed_pdf_status' => data_get($storedTerms, 'docusign.signed_pdf_status'),
                    'signed_pdf_retrieval_failure_code' => data_get($storedTerms, 'docusign.signed_pdf_retrieval_failure_code'),
                    'commercial_snapshot_verified' => $snapshotIntegrityError === null,
                ]);

            return $paidPayment ?? $pendingPayment ?? $activeOrHistoricalOperation?->payment;
        }, 3);
    }

    public function registrarInconsistenciaDocuSign(ContratoReserva $contract, string $code, array $details = []): void
    {
        DB::transaction(function () use ($contract, $code, $details): void {
            $reservation = Reserva::query()->whereKey($contract->reservation_id)->lockForUpdate()->first();
            if (! $reservation) return;
            CharterPaymentOperation::query()->where('reservation_id', $reservation->id)->orderBy('generation')
                ->lockForUpdate()->get();
            Pago::query()->where('reservation_id', $reservation->id)->orderBy('id')->lockForUpdate()->get();
            $flight = $reservation->flight_request_id
                ? SolicitudVuelo::query()->whereKey($reservation->flight_request_id)->lockForUpdate()->first()
                : null;
            $lockedContract = ContratoReserva::query()->whereKey($contract->id)->lockForUpdate()->first();
            if (! $lockedContract || (int) $lockedContract->reservation_id !== (int) $reservation->id) return;
            $this->recordException($reservation, $flight, $lockedContract, $code, $details);
            $this->audit(null, $lockedContract, 'docusign_contract_inconsistency',
                'DocuSign reportó evidencia contractual que requiere revisión.', 'review_required', $details + ['code' => $code]);
        }, 3);
    }

    private function latestPayment($payments): ?Pago
    {
        return $payments->sortByDesc('id')->first();
    }

    private function paidPaymentMatchesObligation(Pago $payment, Reserva $reservation): bool
    {
        $snapshotAmount = (int) round((float) data_get($reservation->commercial_snapshot, 'total_amount', 0) * 100);
        $paymentAmount = (int) round((float) $payment->amount * 100);

        return $snapshotAmount > 0 && $paymentAmount === $snapshotAmount
            && strtoupper((string) $payment->currency) === strtoupper((string) data_get($reservation->commercial_snapshot, 'currency', ''));
    }

    private function verifiedCompletionTime(mixed $value): \Illuminate\Support\Carbon
    {
        try {
            return filled($value) ? now()->parse((string) $value) : now();
        } catch (Throwable) {
            return now();
        }
    }

    private function recordException(Reserva $reservation, ?SolicitudVuelo $flight, ContratoReserva $contract,
        string $code, array $details): void
    {
        $snapshot = is_array($reservation->commercial_snapshot) ? $reservation->commercial_snapshot : [];
        $amount = preg_match('/^\d+(?:\.\d{1,2})?$/', (string) ($snapshot['total_amount'] ?? ''))
            ? (int) round((float) $snapshot['total_amount'] * 100) : 0;
        $currency = strtoupper((string) ($snapshot['currency'] ?? $reservation->currency ?? 'USD'));
        if (! preg_match('/^[A-Z]{3}$/', $currency)) $currency = 'USD';
        $key = 'unresolved:contract:'.$contract->id.':'.$code;
        DB::table('charter_payment_exceptions')->updateOrInsert(['stripe_payment_intent_id' => $key], [
            'reservation_id' => $reservation->id,
            'flight_request_id' => $flight?->id,
            'amount_minor' => $amount,
            'currency' => $currency,
            'status' => 'open',
            'code' => $code,
            'details' => json_encode(['contract_id' => $contract->id,
                'envelope_id' => $contract->docusign_envelope_id, ...$details], JSON_INVALID_UTF8_SUBSTITUTE),
            'updated_at' => now(),
            'created_at' => now(),
        ]);
        Log::warning('DocuSign contract requires financial review.', [
            'contract_id' => $contract->id, 'reservation_id' => $reservation->id, 'code' => $code,
        ]);
    }

    private function audit(?Usuario $actor, ContratoReserva $contract, string $action, string $description,
        string $result, array $metadata = []): void
    {
        app(\App\Servicios\Administracion\AdminAuditServicio::class)->record(
            actor: $actor,
            action: $action,
            module: 'reservation_contracts',
            entity: 'reservation_contract',
            entityId: (string) $contract->id,
            after: ['contract_id' => $contract->id, 'reservation_id' => $contract->reservation_id, ...$metadata],
            result: $result,
            description: $description,
        );
    }
}
