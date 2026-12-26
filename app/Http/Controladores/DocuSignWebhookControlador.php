<?php

namespace App\Http\Controladores;

use App\Modelos\ContratoReserva;
use App\Servicios\Contratos\ContratoPdfServicio;
use App\Servicios\Contratos\ContratoReservaServicio;
use App\Servicios\Contratos\DocuSignServicio;
use App\Servicios\EmptyLegs\EmptyLegDocuSignService;
use App\Servicios\EmptyLegs\EmptyLegDocuSignProfileResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use Throwable;

class DocuSignWebhookControlador extends ControladorBase
{
    public function handle(
        Request $request,
        DocuSignServicio $docuSignServicio,
        ContratoPdfServicio $contratoPdfServicio,
        ContratoReservaServicio $contratoReservaServicio,
    ) {
        abort_if(config('financial_environment.environment') === 'demo', 503, 'DOCUSIGN_DISABLED_IN_FINANCIAL_DEMO');
        $secret = trim((string) config('services.docusign.webhook_secret'));
        $signature = trim((string) $request->header('X-DocuSign-Signature-1'));
        $expectedSignature = $secret !== ''
            ? base64_encode(hash_hmac('sha256', $request->getContent(), $secret, true))
            : '';
        if ($secret === '' || $signature === '' || ! hash_equals($expectedSignature, $signature)) {
            Log::warning('Webhook DocuSign rechazado por firma HMAC inválida.', [
                'secret_configured' => $secret !== '',
                'signature_present' => $signature !== '',
            ]);

            return response()->json([
                'success' => false,
                'code' => 'INVALID_WEBHOOK_SIGNATURE',
                'message' => 'Webhook de DocuSign inválido.',
            ], 401);
        }

        $payload = $request->all();
        $envelopeId = $this->extractEnvelopeId($payload);
        $docusignStatus = $this->extractStatus($payload);
        if ($envelopeId === '' || $docusignStatus === '') {
            return response()->json(['success' => false, 'code' => 'INVALID_DOCUSIGN_EVENT'], 422);
        }

        // Empty Legs envelopes are only accepted on their profile-specific route.
        if (\App\Modelos\EmptyLegContractDocument::query()->where('docusign_envelope_id', $envelopeId)->exists()) {
            return response()->json(['success' => false, 'code' => 'EMPTY_LEG_DOCUSIGN_WRONG_WEBHOOK'], 409);
        }

        $contract = ContratoReserva::query()
            ->where('docusign_envelope_id', $envelopeId)
            ->with(['reservation.client', 'reservation.flightRequest', 'reservation.payments'])
            ->first();

        if (! $contract) {
            $historicalContract = ContratoReserva::query()
                ->whereJsonContains('terms_snapshot->docusign->previous_envelope_ids', $envelopeId)
                ->first();
            $this->auditEvent(null, $historicalContract ? 'docusign_stale_envelope_ignored' : 'docusign_unknown_envelope', [
                'envelope_id' => $envelopeId,
                'event_status' => $docusignStatus,
                'contract_id' => $historicalContract?->id,
                'reservation_id' => $historicalContract?->reservation_id,
            ]);

            if ($historicalContract) {
                return response()->json(['success' => true, 'received' => true, 'stale_envelope' => true]);
            }

            return response()->json(['success' => true, 'received' => true]);
        }

        $claimedContractId = data_get($payload, 'data.contractId') ?? data_get($payload, 'contractId');
        $claimedReservationId = data_get($payload, 'data.reservationId') ?? data_get($payload, 'reservationId');
        if (($claimedContractId !== null && (int) $claimedContractId !== (int) $contract->id)
            || ($claimedReservationId !== null && (int) $claimedReservationId !== (int) $contract->reservation_id)) {
            $contratoReservaServicio->registrarInconsistenciaDocuSign($contract,
                'contract_docusign_payload_identity_mismatch', [
                    'event_id' => $this->extractEventId($payload),
                    'claimed_contract_id' => $claimedContractId,
                    'claimed_reservation_id' => $claimedReservationId,
                ]);

            return response()->json(['success' => false, 'code' => 'DOCUSIGN_CONTRACT_IDENTITY_MISMATCH'], 409);
        }

        if ($docusignStatus !== 'completed') {
            DB::transaction(function () use ($contract, $payload, $envelopeId, $docusignStatus): void {
                $reservation = \App\Modelos\Reserva::query()->whereKey($contract->reservation_id)->lockForUpdate()->first();
                $locked = ContratoReserva::query()->whereKey($contract->id)->lockForUpdate()->first();
                if (! $locked || (int) $locked->reservation_id !== (int) $reservation?->id
                    || ! hash_equals((string) $locked->docusign_envelope_id, $envelopeId)) {
                    return;
                }

                $currentStatus = strtolower(trim((string) $locked->docusign_status));
                $locked->update(['last_webhook_payload' => $this->safeEventEvidence($payload, $envelopeId, $docusignStatus)]);
                if ($this->isStatusRegression($currentStatus, $docusignStatus)) {
                    $this->auditEvent($locked, 'docusign_out_of_order_event_ignored', [
                        'event_status' => $docusignStatus, 'stored_status' => $currentStatus,
                    ]);

                    return;
                }
                if ($currentStatus === 'completed' || $locked->completed_at) {
                    return;
                }
                $locked->update(['docusign_status' => $docusignStatus]);
                $this->auditEvent($locked, 'docusign_envelope_status_updated', [
                    'event_status' => $docusignStatus,
                ]);
            }, 3);

            return response()->json(['success' => true, 'received' => true]);
        }

        try {
            $contract = $contract->fresh(['reservation.client']);
            $alreadyCompleted = $contract->completed_at !== null
                || strtolower((string) $contract->docusign_status) === 'completed';
            $signedPdfPath = $contract->signed_pdf_path;

            if (! $alreadyCompleted || blank($signedPdfPath)) {
                $verified = filled($contract->signer_email) && filled($contract->client_user_id)
                    && $docuSignServicio->verificarEnvelopeCompletado(
                    $envelopeId,
                    (string) $contract->signer_email,
                    (string) $contract->client_user_id,
                );
                if (! $verified) {
                    $contratoReservaServicio->registrarInconsistenciaDocuSign($contract,
                        'contract_docusign_signer_verification_failed', [
                            'event_id' => $this->extractEventId($payload),
                            'event_status' => $docusignStatus,
                            'expected_signer_email_hash' => hash('sha256', strtolower((string) $contract->signer_email)),
                        ]);

                    return response()->json(['success' => false, 'code' => 'DOCUSIGN_SIGNER_VERIFICATION_FAILED'], 409);
                }
            }

            if (blank($signedPdfPath)) {
                $retrievalAttempt = (int) data_get($contract->terms_snapshot, 'docusign.signed_pdf_retrieval_attempts', 0) + 1;
                $pdfRetrievalStage = 'download';
                try {
                    $signedPdf = $docuSignServicio->descargarPdfCombinado($envelopeId);
                    if (! str_starts_with($signedPdf, '%PDF-')) {
                        throw new \RuntimeException('DocuSign devolvió un documento que no es un PDF válido.');
                    }
                    $pdfRetrievalStage = 'storage';
                    $signedPdfPath = $contratoPdfServicio->guardarPdfFirmado(
                        (int) $contract->reservation_id,
                        $envelopeId,
                        $signedPdf
                    );
                } catch (Throwable $pdfException) {
                    // Signature and PDF availability are distinct. A verified completion
                    // is persisted; a later completed event retries PDF retrieval.
                    $signedPdfPath = null;
                    $pdfRetrievalFailure = $pdfRetrievalStage.'_failed';
                    $pdfRetrievalFailedAt = now()->toIso8601String();
                    Log::warning('La firma DocuSign fue verificada pero el PDF firmado aún no está disponible.', [
                        'contract_id' => $contract->id,
                        'envelope_id' => $envelopeId,
                        'failure_code' => $pdfRetrievalFailure,
                        'exception_class' => $pdfException::class,
                    ]);
                }
            }

            $termsSnapshot = is_array($contract->terms_snapshot) ? $contract->terms_snapshot : [];
            $termsSnapshot['docusign'] = [
                ...((array) ($termsSnapshot['docusign'] ?? [])),
                'completed_via' => 'webhook',
                'status' => 'completed',
                'completed_at' => data_get($payload, 'data.completedDateTime')
                    ?? data_get($payload, 'data.statusChangedDateTime')
                    ?? now()->toIso8601String(),
                'event_id' => $this->extractEventId($payload),
                'signed_pdf_status' => filled($signedPdfPath) ? 'available' : 'pending_retrieval',
                'signed_pdf_retrieval_attempts' => $retrievalAttempt ?? (int) data_get($contract->terms_snapshot, 'docusign.signed_pdf_retrieval_attempts', 0),
                'signed_pdf_last_attempt_at' => isset($retrievalAttempt)
                    ? now()->toIso8601String() : data_get($contract->terms_snapshot, 'docusign.signed_pdf_last_attempt_at'),
                'signed_pdf_retrieval_failure_code' => $signedPdfPath ? null : ($pdfRetrievalFailure ?? null),
                'signed_pdf_last_failure_code' => $pdfRetrievalFailure ?? data_get($contract->terms_snapshot, 'docusign.signed_pdf_last_failure_code'),
                'signed_pdf_recovered_at' => filled($signedPdfPath) && data_get($contract->terms_snapshot, 'docusign.signed_pdf_status') === 'pending_retrieval'
                    ? now()->toIso8601String() : data_get($contract->terms_snapshot, 'docusign.signed_pdf_recovered_at'),
                'signed_pdf_last_failure_at' => $pdfRetrievalFailedAt ?? data_get($contract->terms_snapshot, 'docusign.signed_pdf_last_failure_at'),
            ];

            $paymentOrder = $contratoReservaServicio->registrarFirma(
                $contract->reservation,
                $contract,
                $contract->reservation->client,
                $termsSnapshot,
                $signedPdfPath,
                $docusignStatus,
                $envelopeId,
            );

            return response()->json([
                'success' => true,
                'received' => true,
                'duplicate' => $alreadyCompleted,
                'contract_id' => $contract->id,
                'payment_order_id' => $paymentOrder?->id,
                'signed_pdf_available' => filled($contract->fresh()->signed_pdf_path),
            ]);
        } catch (Throwable $exception) {
            Log::warning('No fue posible completar el webhook de DocuSign.', [
                'contract_id' => $contract->id,
                'envelope_id' => $contract->docusign_envelope_id,
                'message' => $exception->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'No fue posible procesar el webhook de DocuSign.',
            ], 500);
        }
    }

    public function emptyLegWebhook(Request $request, string $scope)
    {
        abort_unless(in_array($scope, ['test', 'live'], true), 404);
        $profiles = app(EmptyLegDocuSignProfileResolver::class);
        if (! $this->hasValidEmptyLegHmac($request, $profiles->webhookSecrets($scope))) {
            return response()->json(['success' => false, 'code' => 'INVALID_EMPTY_LEG_DOCUSIGN_WEBHOOK_SIGNATURE'], 401);
        }

        $payload = $request->all();
        $event = Str::lower(trim((string) data_get($payload, 'event', '')));
        $envelopeId = $this->extractEnvelopeId($payload);
        $status = $this->extractEmptyLegStatus($payload);
        $recipientId = trim((string) data_get($payload, 'data.recipientId', ''));
        if ($envelopeId === '' || $status === '' || (str_starts_with($event, 'recipient-') && $recipientId === '')) {
            return response()->json(['success' => false, 'code' => 'INVALID_DOCUSIGN_EVENT'], 422);
        }

        $document = \App\Modelos\EmptyLegContractDocument::query()
            ->where('docusign_envelope_id', $envelopeId)
            ->with('contract.booking')
            ->first();
        if (! $document || ! $document->contract?->booking) {
            return response()->json(['success' => false, 'code' => 'EMPTY_LEG_DOCUSIGN_ENVELOPE_UNKNOWN'], 404);
        }
        $persistedScope = (bool) $document->contract->booking->is_test ? 'test' : 'live';
        if (! hash_equals($persistedScope, $scope)) {
            return response()->json(['success' => false, 'code' => 'EMPTY_LEG_DOCUSIGN_SCOPE_MISMATCH'], 409);
        }
        if (! $profiles->accountMatchesWebhook($scope, $payload)) {
            return response()->json(['success' => false, 'code' => 'EMPTY_LEG_DOCUSIGN_ACCOUNT_MISMATCH'], 409);
        }
        try {
            $result = app(EmptyLegDocuSignService::class)->handle($envelopeId, $status, $payload, $scope);

            return response()->json(['success' => true, 'received' => true, ...$result]);
        } catch (Throwable $exception) {
            Log::warning('No fue posible procesar el webhook DocuSign Empty Legs.', [
                'scope' => $scope,
                'envelope_id_hash' => hash('sha256', $envelopeId),
                'exception_class' => $exception::class,
            ]);

            return response()->json(['success' => false, 'code' => 'EMPTY_LEG_DOCUSIGN_WEBHOOK_FAILED'], 409);
        }
    }

    private function extractEnvelopeId(array $payload): string
    {
        return (string) (
            data_get($payload, 'data.envelopeId')
            ?? data_get($payload, 'envelopeId')
            ?? data_get($payload, 'envelopeSummary.envelopeId')
            ?? data_get($payload, 'EnvelopeID')
            ?? ''
        );
    }

    private function extractStatus(array $payload): string
    {
        $rawStatus = Str::lower(trim((string) (
            data_get($payload, 'data.status')
            ?? data_get($payload, 'status')
            ?? data_get($payload, 'envelopeSummary.status')
            ?? data_get($payload, 'Status')
            ?? ''
        )));

        if ($rawStatus === 'completed') {
            return 'completed';
        }

        if ($rawStatus !== '') {
            return in_array($rawStatus, ['created', 'sent', 'delivered', 'signed', 'declined', 'voided', 'expired', 'error', 'signing', 'draft'], true)
                ? $rawStatus : '';
        }

        return Str::lower(trim((string) (data_get($payload, 'event') ?? ''))) === 'envelope-completed'
            ? 'completed' : '';
    }

    private function extractEmptyLegStatus(array $payload): string
    {
        $eventStatus = match (Str::lower(trim((string) data_get($payload, 'event', '')))) {
            'envelope-completed' => 'completed',
            'envelope-declined' => 'declined',
            'envelope-voided' => 'voided',
            'recipient-completed' => 'recipient_completed',
            'recipient-declined' => 'recipient_declined',
            default => '',
        };
        if ($eventStatus !== '') return $eventStatus;

        $rawStatus = Str::lower(trim((string) (
            data_get($payload, 'data.status')
            ?? data_get($payload, 'status')
            ?? data_get($payload, 'data.envelopeSummary.status')
            ?? ''
        )));

        if ($rawStatus === 'completed') {
            return 'completed';
        }

        if ($rawStatus !== '') {
            return in_array($rawStatus, ['created', 'sent', 'delivered', 'signed', 'declined', 'voided', 'expired', 'error', 'signing', 'draft'], true)
                ? $rawStatus : '';
        }

        return '';
    }

    /** Validate matching Signature-N header/key pairs using only the selected Empty Legs profile. */
    private function hasValidEmptyLegHmac(Request $request, array $secrets): bool
    {
        if ($secrets === []) return false;

        $body = $request->getContent();
        foreach (array_values($secrets) as $offset => $secret) {
            $signature = trim((string) $request->header('X-DocuSign-Signature-'.($offset + 1), ''));
            if ($signature === '' || trim((string) $secret) === '') continue;

            $expected = base64_encode(hash_hmac('sha256', $body, (string) $secret, true));
            if (hash_equals($expected, $signature)) return true;
        }

        return false;
    }

    private function isStatusRegression(string $currentStatus, string $incomingStatus): bool
    {
        $rank = [
            'draft' => 0,
            'created' => 1,
            'sent' => 2,
            'delivered' => 3,
            'signed' => 4,
            'completed' => 5,
            'declined' => 4,
            'voided' => 4,
            'expired' => 4,
            'error' => 4,
        ];

        if ($currentStatus === 'completed') {
            return $incomingStatus !== 'completed';
        }
        return isset($rank[$currentStatus], $rank[$incomingStatus])
            && $rank[$incomingStatus] < $rank[$currentStatus];
    }

    private function extractEventId(array $payload): ?string
    {
        $eventId = trim((string) (data_get($payload, 'eventId') ?? data_get($payload, 'data.eventId') ?? ''));

        return $eventId !== '' ? mb_substr($eventId, 0, 255) : null;
    }

    private function safeEventEvidence(array $payload, string $envelopeId, string $status): array
    {
        return array_filter([
            'envelope_id' => $envelopeId,
            'status' => $status,
            'event_id' => $this->extractEventId($payload),
            'event' => mb_substr((string) (data_get($payload, 'event') ?? ''), 0, 100),
            'completed_at' => data_get($payload, 'data.completedDateTime')
                ?? data_get($payload, 'data.statusChangedDateTime'),
            'received_at' => now()->toIso8601String(),
        ], fn ($value) => $value !== null && $value !== '');
    }

    private function auditEvent(?ContratoReserva $contract, string $action, array $metadata): void
    {
        app(\App\Servicios\Administracion\AdminAuditServicio::class)->record(
            actor: null,
            action: $action,
            module: 'reservation_contracts',
            entity: 'docusign_envelope',
            entityId: (string) ($contract?->id ?? ($metadata['envelope_id'] ?? 'unknown')),
            after: ['contract_id' => $contract?->id, 'reservation_id' => $contract?->reservation_id, ...$metadata],
            result: str_contains($action, 'ignored') ? 'ignored' : 'recorded',
            description: 'Evento DocuSign procesado por la integración contractual Charter.',
        );
    }
}
