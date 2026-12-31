<?php

namespace App\Http\Controladores;

use App\Modelos\ContratoReserva;
use App\Modelos\Reserva;
use App\Servicios\Administracion\AdminAuditServicio;
use App\Servicios\Contratos\ContratoPdfServicio;
use App\Servicios\Contratos\DocuSignServicio;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class CharterContractEnvelopeReviewAdminControlador extends ControladorBase
{
    private const ACTIVE_ENVELOPE_STATUSES = ['created', 'sent', 'delivered', 'signing'];

    public function show(Reserva $reservation, DocuSignServicio $docuSign, ContratoPdfServicio $pdf): JsonResponse
    {
        $contract = $reservation->contract()->first();
        if (! $contract || blank($contract->docusign_envelope_id)) {
            return $this->ok(['review' => ['required' => false, 'eligible' => false, 'reason' => 'no_active_envelope']]);
        }

        try {
            $remote = $docuSign->inspeccionarEnvelopeCharter((string) $contract->docusign_envelope_id);
        } catch (Throwable) {
            return response()->json([
                'success' => false,
                'code' => 'CHARTER_ENVELOPE_INSPECTION_FAILED',
                'message' => 'No se pudo consultar el estado real del envelope. No se realizó ningún cambio.',
            ], 503);
        }

        $terms = is_array($contract->terms_snapshot) ? $contract->terms_snapshot : [];
        $document = (array) ($terms['contract_document'] ?? []);
        $remoteStatus = strtolower((string) ($remote['status'] ?? 'unknown'));
        $remoteHash = strtolower((string) data_get($remote, 'document.sha256', ''));
        try {
            $localHash = filled($contract->contract_pdf_path) ? $pdf->sha256((string) $contract->contract_pdf_path) : null;
        } catch (Throwable) {
            return response()->json(['success' => false, 'code' => 'CHARTER_LOCAL_DOCUMENT_INSPECTION_FAILED',
                'message' => 'No se pudo verificar el PDF local. No se realizó ningún cambio.'], 503);
        }
        $localCurrent = ($document['template_version'] ?? null) === ContratoPdfServicio::CURRENT_CHARTER_TEMPLATE_VERSION
            && (int) ($document['document_version'] ?? 0) > 0
            && ($document['pdf_sha256'] ?? null) === $localHash
            && ($document['pdf_path'] ?? null) === $contract->contract_pdf_path;
        $remoteCurrent = $localCurrent && $remoteHash !== '' && hash_equals((string) $document['pdf_sha256'], $remoteHash);
        $completed = in_array($remoteStatus, ['completed'], true)
            || $contract->completed_at !== null
            || strtolower((string) $contract->docusign_status) === 'completed';
        $partial = collect($remote['recipients'] ?? [])->contains(fn ($recipient) => strtolower((string) ($recipient['status'] ?? '')) === 'completed');
        $active = in_array($remoteStatus, self::ACTIVE_ENVELOPE_STATUSES, true);
        $eligible = $active && ! $completed && ! $remoteCurrent && $remoteHash !== '';
        $reason = $completed ? 'completed_contract_immutable'
            : (! $active ? 'envelope_not_active'
                : ($remoteCurrent ? 'document_already_current'
                    : ($remoteHash === '' ? 'remote_document_hash_unavailable' : null)));

        return $this->ok(['review' => [
            'required' => ! $remoteCurrent,
            'eligible' => $eligible,
            'reason' => $reason,
            'contract_id' => (int) $contract->id,
            'reservation_id' => (int) $reservation->id,
            'envelope_id' => (string) $contract->docusign_envelope_id,
            'envelope_status' => $remoteStatus,
            'envelope_created_at' => $remote['created_at'] ?? null,
            'envelope_status_changed_at' => $remote['status_changed_at'] ?? null,
            'document' => $remote['document'] ?? null,
            'current_document' => [
                'template_version' => $document['template_version'] ?? null,
                'document_version' => $document['document_version'] ?? null,
                'pdf_sha256' => $localHash,
                'pdf_path' => $contract->contract_pdf_path,
            ],
            'document_matches_current' => $remoteCurrent,
            'has_partial_signatures' => $partial,
            'recipients' => $remote['recipients'] ?? [],
            'contract_completed' => $completed,
        ]]);
    }

    public function replace(
        Request $request,
        Reserva $reservation,
        DocuSignServicio $docuSign,
        ContratoPdfServicio $pdf,
        AdminAuditServicio $audit,
    ): JsonResponse {
        $data = $request->validate([
            'confirmation' => ['required', 'in:REEMPLAZAR_ENVELOPE_CHARTER'],
            'reason' => ['required', 'string', 'min:20', 'max:500'],
            'expected_envelope_id' => ['required', 'string', 'max:120'],
            'expected_document_sha256' => ['required', 'regex:/^[a-f0-9]{64}$/i'],
            'reviewed_partial_signatures' => ['sometimes', 'boolean'],
        ]);
        $idempotencyKey = trim((string) $request->header('Idempotency-Key'));
        if (strlen($idempotencyKey) < 16 || strlen($idempotencyKey) > 120) {
            return response()->json(['success' => false, 'code' => 'IDEMPOTENCY_KEY_REQUIRED'], 422);
        }
        $keyHash = hash('sha256', $idempotencyKey);
        $reason = trim($data['reason']);
        $expectedEnvelopeId = trim($data['expected_envelope_id']);
        $expectedRemoteHash = strtolower($data['expected_document_sha256']);
        $reviewedPartial = (bool) ($data['reviewed_partial_signatures'] ?? false);

        $begin = DB::transaction(function () use ($reservation, $expectedEnvelopeId, $expectedRemoteHash, $keyHash, $reason, $reviewedPartial, $request) {
            Reserva::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            $contract = ContratoReserva::query()->where('reservation_id', $reservation->id)->lockForUpdate()->firstOrFail();
            $terms = is_array($contract->terms_snapshot) ? $contract->terms_snapshot : [];
            $docusign = (array) ($terms['docusign'] ?? []);
            $operation = (array) ($docusign['replacement_operation'] ?? []);
            if (($operation['key_hash'] ?? null) === $keyHash
                && ($operation['stage'] ?? null) === 'completed'
                && filled($contract->docusign_envelope_id)) {
                return ['replay' => true, 'contract' => $contract->fresh()];
            }
            if (in_array(($operation['stage'] ?? ''), ['cancelled_pending_new_envelope', 'new_envelope_failed'], true)) {
                if (filled($contract->docusign_envelope_id)
                    && in_array(strtolower((string) $contract->docusign_status), self::ACTIVE_ENVELOPE_STATUSES, true)) {
                    return ['replay' => true, 'contract' => $contract->fresh()];
                }
                $operation['key_hash'] = $keyHash;
                $operation['stage'] = 'cancelled_pending_new_envelope';
                $docusign['replacement_operation'] = $operation;
                $terms['docusign'] = $docusign;
                $contract->forceFill(['terms_snapshot' => $terms])->save();
                return ['resume' => true, 'contract' => $contract->fresh(), 'operation' => $operation];
            }
            if (in_array(($operation['stage'] ?? ''), ['inspecting', 'voiding'], true)) {
                return ['error' => ($operation['key_hash'] ?? null) === $keyHash
                    ? 'IDEMPOTENCY_REQUEST_IN_PROGRESS' : 'CONTRACT_ENVELOPE_REPLACEMENT_IN_PROGRESS'];
            }
            if ($contract->completed_at || strtolower((string) $contract->docusign_status) === 'completed' || filled($contract->signed_pdf_path)) {
                return ['error' => 'COMPLETED_CONTRACT_IMMUTABLE'];
            }
            if ((string) $contract->docusign_envelope_id !== $expectedEnvelopeId
                || ! in_array(strtolower((string) $contract->docusign_status), self::ACTIVE_ENVELOPE_STATUSES, true)) {
                return ['error' => 'CONTRACT_ENVELOPE_CHANGED'];
            }

            $docusign['replacement_operation'] = [
                ...$operation,
                'key_hash' => $keyHash,
                'stage' => 'inspecting',
                'envelope_id' => $expectedEnvelopeId,
                'expected_document_sha256' => $expectedRemoteHash,
                'reason' => $reason,
                'reviewed_partial_signatures' => $reviewedPartial,
                'requested_by_admin_id' => (int) $request->user()->id,
                'requested_at' => $operation['requested_at'] ?? now()->toIso8601String(),
            ];
            $terms['docusign'] = $docusign;
            $contract->forceFill(['terms_snapshot' => $terms])->save();

            return ['contract' => $contract->fresh(), 'operation' => $docusign['replacement_operation']];
        }, 3);

        if (isset($begin['error'])) {
            $statusCode = $begin['error'] === 'CONTRACT_ENVELOPE_REPLACEMENT_IN_PROGRESS' ? 409 : 422;
            return response()->json(['success' => false, 'code' => $begin['error']], $statusCode);
        }
        if (! empty($begin['replay'])) {
            return $this->ok(['replacement' => ['completed' => true,
                'new_envelope_id' => $begin['contract']->docusign_envelope_id,
                'client_can_reopen_signing' => true], 'signing_url_available' => true]);
        }
        if (! empty($begin['resume'])) {
            $request->attributes->set('charter_envelope_replacement_resume', true);
            $resumeResponse = app(ReservaControlador::class)->startEmbeddedSigning($request, $reservation->fresh(), $docuSign, $pdf);
            if ($resumeResponse->getStatusCode() >= 400) {
                return response()->json(['success' => false, 'code' => 'CHARTER_REPLACEMENT_RETRY_REQUIRED',
                    'message' => 'La sustitución sigue pendiente. Puedes reintentar desde esta reservación con la misma clave de idempotencia.'], 503);
            }
            $resumeBody = json_decode((string) $resumeResponse->getContent(), true) ?: [];
            $resumeEnvelope = (string) ($resumeBody['envelope_id'] ?? data_get($resumeBody, 'data.envelope_id', ''));
            $resumedContract = $reservation->fresh()->contract;
            if ($resumedContract) {
                $this->completeOperation($resumedContract, $keyHash, $resumeEnvelope);
            }
            return $this->ok(['replacement' => ['completed' => true, 'new_envelope_id' => $resumeEnvelope,
                'client_can_reopen_signing' => true], 'signing_url_available' => filled($resumeEnvelope)]);
        }
        $contract = $begin['contract'];
        $operation = $begin['operation'];

        try {
            $remote = $docuSign->inspeccionarEnvelopeCharter($expectedEnvelopeId);
        } catch (Throwable) {
            $this->recordStage($contract, $keyHash, 'inspection_failed');
            return response()->json(['success' => false, 'code' => 'CHARTER_ENVELOPE_INSPECTION_FAILED',
                'message' => 'No se pudo confirmar el estado de DocuSign. El envelope se conserva sin cambios.'], 503);
        }
        $remoteStatus = strtolower((string) ($remote['status'] ?? 'unknown'));
        if ($remoteStatus === 'completed') {
            $this->recordStage($contract, $keyHash, 'blocked_completed');
            return response()->json(['success' => false, 'code' => 'COMPLETED_ENVELOPE_CANNOT_BE_REPLACED'], 409);
        }
        $actualHash = strtolower((string) data_get($remote, 'document.sha256', ''));
        if ($actualHash === '' || ! hash_equals($expectedRemoteHash, $actualHash)) {
            $this->recordStage($contract, $keyHash, 'blocked_document_changed');
            return response()->json(['success' => false, 'code' => 'ENVELOPE_DOCUMENT_CHANGED_SINCE_REVIEW'], 409);
        }
        if (! in_array($remoteStatus, [...self::ACTIVE_ENVELOPE_STATUSES, 'voided'], true)) {
            $this->recordStage($contract, $keyHash, 'blocked_terminal_envelope');
            return response()->json(['success' => false, 'code' => 'ENVELOPE_NOT_REPLACEABLE'], 409);
        }
        $currentDocument = (array) data_get($contract->terms_snapshot, 'contract_document', []);
        $metadataClaimsCurrent = ($currentDocument['template_version'] ?? null) === ContratoPdfServicio::CURRENT_CHARTER_TEMPLATE_VERSION
            && (int) ($currentDocument['document_version'] ?? 0) > 0;
        try {
            $currentLocalHash = filled($contract->contract_pdf_path) ? $pdf->sha256((string) $contract->contract_pdf_path) : null;
        } catch (Throwable) {
            $currentLocalHash = null;
        }
        if ($metadataClaimsCurrent && (! is_string($currentLocalHash)
            || ! hash_equals((string) ($currentDocument['pdf_sha256'] ?? ''), $currentLocalHash))) {
            $this->recordStage($contract, $keyHash, 'blocked_local_document_integrity');
            return response()->json(['success' => false, 'code' => 'CHARTER_LOCAL_DOCUMENT_INTEGRITY_REVIEW_REQUIRED',
                'message' => 'No se pudo verificar la integridad del PDF contractual local. El envelope se conservó sin cambios.'], 409);
        }
        $alreadyCurrent = $metadataClaimsCurrent
            && is_string($currentLocalHash)
            && hash_equals((string) ($currentDocument['pdf_sha256'] ?? ''), $currentLocalHash)
            && hash_equals((string) ($currentDocument['pdf_sha256'] ?? ''), $actualHash);
        if ($alreadyCurrent) {
            $this->recordStage($contract, $keyHash, 'blocked_current_document');
            return response()->json(['success' => false, 'code' => 'CONTRACT_DOCUMENT_ALREADY_CURRENT'], 409);
        }
        $hasPartialSignatures = collect($remote['recipients'] ?? [])->contains(
            fn ($recipient) => strtolower((string) ($recipient['status'] ?? '')) === 'completed',
        );
        if ($hasPartialSignatures && ! $reviewedPartial) {
            $this->recordStage($contract, $keyHash, 'partial_review_required');
            return response()->json(['success' => false, 'code' => 'PARTIAL_SIGNATURE_REVIEW_REQUIRED'], 409);
        }

        $documentId = trim((string) data_get($remote, 'document.document_id', '1')) ?: '1';
        $stagedPdfPath = (string) ($operation['staged_pdf_path'] ?? '');
        try {
            $stagedHash = $stagedPdfPath !== '' ? $pdf->sha256($stagedPdfPath) : null;
        } catch (Throwable) {
            $stagedHash = null;
        }
        if (! is_string($stagedHash) || ! hash_equals($actualHash, strtolower($stagedHash))) {
            try {
                $remotePdfBytes = $docuSign->descargarDocumentoEnvelopeCharter($expectedEnvelopeId, $documentId);
                $downloadedHash = hash('sha256', $remotePdfBytes);
                if (! hash_equals($actualHash, $downloadedHash)) {
                    $this->recordStage($contract, $keyHash, 'blocked_document_changed');
                    return response()->json(['success' => false, 'code' => 'ENVELOPE_DOCUMENT_CHANGED_SINCE_REVIEW'], 409);
                }
                $archived = $pdf->archivarDocumentoEnvelope((int) $reservation->id, $expectedEnvelopeId, $remotePdfBytes);
                $stagedPdfPath = (string) $archived['path'];
                $this->recordStage($contract, $keyHash, 'inspecting', ['staged_pdf_path' => $stagedPdfPath,
                    'staged_pdf_sha256' => $archived['sha256']]);
            } catch (Throwable) {
                $this->recordStage($contract, $keyHash, 'inspection_failed');
                return response()->json(['success' => false, 'code' => 'ENVELOPE_DOCUMENT_ARCHIVE_FAILED',
                    'message' => 'No se pudo preservar el PDF remoto; el envelope permanece sin cambios.'], 503);
            }
        }

        if ($remoteStatus !== 'voided') {
            $this->recordStage($contract, $keyHash, 'voiding', ['staged_pdf_path' => $stagedPdfPath,
                'staged_pdf_sha256' => $actualHash]);
            try {
                $docuSign->cancelarEnvelopeCharter($expectedEnvelopeId, 'Sustitución administrativa de contrato Charter: '.$reason);
            } catch (Throwable) {
                $this->recordStage($contract, $keyHash, 'void_failed');
                return response()->json(['success' => false, 'code' => 'DOCUSIGN_ENVELOPE_CANCELLATION_FAILED',
                    'message' => 'DocuSign no confirmó la cancelación. No se generó otro envelope.'], 503);
            }
        }

        $contract = DB::transaction(function () use ($contract, $reservation, $keyHash, $operation, $remote, $reason, $request, $expectedEnvelopeId, $stagedPdfPath) {
            Reserva::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            $locked = ContratoReserva::query()->whereKey($contract->id)->lockForUpdate()->firstOrFail();
            $terms = is_array($locked->terms_snapshot) ? $locked->terms_snapshot : [];
            $docusign = (array) ($terms['docusign'] ?? []);
            $currentOperation = (array) ($docusign['replacement_operation'] ?? []);
            if (($currentOperation['key_hash'] ?? null) !== $keyHash
                || (string) $locked->docusign_envelope_id !== $expectedEnvelopeId
                || $locked->completed_at || filled($locked->signed_pdf_path)) {
                throw new RuntimeException('Contract changed while DocuSign replacement was in progress.');
            }
            $document = (array) ($terms['contract_document'] ?? []);
            $history = array_values((array) ($terms['envelope_history'] ?? []));
            $history[] = [
                'envelope_id' => $expectedEnvelopeId,
                'remote_status_before_replacement' => $remote['status'] ?? 'unknown',
                'remote_document_sha256' => data_get($remote, 'document.sha256'),
                'remote_document_id' => data_get($remote, 'document.document_id'),
                'archived_remote_pdf_path' => $stagedPdfPath,
                'local_pdf_path' => $locked->contract_pdf_path,
                'local_pdf_sha256' => $document['pdf_sha256'] ?? null,
                'template_version' => $document['template_version'] ?? null,
                'document_version' => $document['document_version'] ?? null,
                'envelope_created_at' => $remote['created_at'] ?? null,
                'envelope_status_changed_at' => $remote['status_changed_at'] ?? null,
                'recipient_states' => $remote['recipients'] ?? [],
                'replacement_reason' => $reason,
                'reviewed_partial_signatures' => (bool) ($operation['reviewed_partial_signatures'] ?? false),
                'replaced_by_admin_id' => (int) $request->user()->id,
                'voided_at' => now()->toIso8601String(),
            ];
            $terms['envelope_history'] = $history;
            $docusign['previous_envelope_ids'] = array_values(array_unique([
                ...((array) ($docusign['previous_envelope_ids'] ?? [])), $expectedEnvelopeId,
            ]));
            $docusign['replacement_operation'] = [
                ...$currentOperation,
                'stage' => 'cancelled_pending_new_envelope',
                'cancelled_at' => now()->toIso8601String(),
            ];
            $terms['docusign'] = $docusign;
            $locked->forceFill([
                'status' => 'generated',
                'docusign_status' => 'voided',
                'docusign_envelope_id' => null,
                'terms_snapshot' => $terms,
            ])->save();

            return $locked->fresh();
        }, 3);

        try {
            $request->attributes->set('charter_envelope_replacement_resume', true);
            $signingResponse = app(ReservaControlador::class)->startEmbeddedSigning($request, $reservation->fresh(), $docuSign, $pdf);
        } catch (\Throwable $exception) {
            $this->recordStage($contract, $keyHash, 'new_envelope_failed');
            $audit->record($request->user(), 'charter_envelope_replacement', 'charter_contracts', 'reservation_contracts',
                $contract->id, ['envelope_id' => $expectedEnvelopeId], ['stage' => 'new_envelope_failed'], $reason,
                'partial_failure', ['remote_document_sha256' => $actualHash], 'Envelope anterior cancelado; el reenvío queda listo para reintento.',
                $request->ip(), $request->userAgent(), $request->header('X-Request-Id'));
            return response()->json(['success' => false, 'code' => 'CHARTER_REPLACEMENT_RETRY_REQUIRED',
                'message' => 'El envelope anterior fue cancelado y su historial quedó guardado. El nuevo envío puede reintentarse desde la misma reserva.'], 503);
        }

        if ($signingResponse->getStatusCode() >= 400) {
            $this->recordStage($contract, $keyHash, 'new_envelope_failed');
            return response()->json(['success' => false, 'code' => 'CHARTER_REPLACEMENT_RETRY_REQUIRED',
                'message' => 'El envelope anterior fue cancelado y su historial quedó guardado. El nuevo envío puede reintentarse desde la misma reserva.'], 503);
        }

        $body = json_decode((string) $signingResponse->getContent(), true) ?: [];
        $newEnvelopeId = (string) ($body['envelope_id'] ?? data_get($body, 'data.envelope_id', ''));
        $newContract = $contract->fresh();
        $terms = is_array($newContract->terms_snapshot) ? $newContract->terms_snapshot : [];
        $docusign = (array) ($terms['docusign'] ?? []);
        $docusign['replacement_operation'] = [
            ...((array) ($docusign['replacement_operation'] ?? [])),
            'stage' => 'completed',
            'new_envelope_id' => $newEnvelopeId,
            'completed_at' => now()->toIso8601String(),
        ];
        $terms['docusign'] = $docusign;
        $newContract->forceFill(['terms_snapshot' => $terms])->save();
        $audit->record($request->user(), 'charter_envelope_replacement', 'charter_contracts', 'reservation_contracts',
            $newContract->id, ['envelope_id' => $expectedEnvelopeId], ['envelope_id' => $newEnvelopeId,
                'template_version' => data_get($terms, 'contract_document.template_version'),
                'document_version' => data_get($terms, 'contract_document.document_version')], $reason,
            'success', ['remote_document_sha256' => $actualHash], 'Envelope Charter sustituido con confirmación administrativa.',
            $request->ip(), $request->userAgent(), $request->header('X-Request-Id'));

        return $this->ok([
            'replacement' => ['completed' => true, 'previous_envelope_id' => $expectedEnvelopeId,
                'new_envelope_id' => $newEnvelopeId, 'client_can_reopen_signing' => true],
            'contract' => $newContract,
            'signing_url_available' => filled($newEnvelopeId),
        ]);
    }

    private function completeOperation(ContratoReserva $contract, string $keyHash, string $envelopeId): void
    {
        DB::transaction(function () use ($contract, $keyHash, $envelopeId): void {
            $locked = ContratoReserva::query()->whereKey($contract->id)->lockForUpdate()->firstOrFail();
            $terms = is_array($locked->terms_snapshot) ? $locked->terms_snapshot : [];
            $docusign = (array) ($terms['docusign'] ?? []);
            $operation = (array) ($docusign['replacement_operation'] ?? []);
            if (($operation['key_hash'] ?? null) !== $keyHash) return;
            $operation['stage'] = 'completed';
            $operation['new_envelope_id'] = $envelopeId;
            $operation['completed_at'] = now()->toIso8601String();
            $docusign['replacement_operation'] = $operation;
            $terms['docusign'] = $docusign;
            $locked->forceFill(['terms_snapshot' => $terms])->save();
        }, 3);
    }

    private function recordStage(ContratoReserva $contract, string $keyHash, string $stage, array $extra = []): void
    {
        DB::transaction(function () use ($contract, $keyHash, $stage, $extra): void {
            $locked = ContratoReserva::query()->whereKey($contract->id)->lockForUpdate()->first();
            if (! $locked) return;
            $terms = is_array($locked->terms_snapshot) ? $locked->terms_snapshot : [];
            $docusign = (array) ($terms['docusign'] ?? []);
            $operation = (array) ($docusign['replacement_operation'] ?? []);
            if (($operation['key_hash'] ?? null) !== $keyHash) return;
            $operation = [...$operation, ...$extra, 'stage' => $stage];
            $operation['updated_at'] = now()->toIso8601String();
            $docusign['replacement_operation'] = $operation;
            $terms['docusign'] = $docusign;
            $locked->forceFill(['terms_snapshot' => $terms])->save();
        }, 3);
    }
}
