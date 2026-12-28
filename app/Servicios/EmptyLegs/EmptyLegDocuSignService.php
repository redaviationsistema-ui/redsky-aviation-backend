<?php

namespace App\Servicios\EmptyLegs;

use App\Modelos\EmptyLegBooking;
use App\Modelos\EmptyLegContractDocument;
use App\Modelos\EmptyLegContract;
use App\Modelos\EmptyLegContractEvent;
use App\Servicios\Contratos\ContratoPdfServicio;
use App\Modelos\Usuario;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class EmptyLegDocuSignService
{
    public function __construct(
        private readonly EmptyLegDocuSignProfileResolver $profiles,
        private readonly EmptyLegContractService $contracts,
        private readonly ContratoPdfServicio $pdf,
    ) {}

    public function start(EmptyLegBooking $booking, int $actorId): array
    {
        $scope = (bool) $booking->is_test ? 'test' : 'live';
        $docuSign = $this->profiles->forBooking($booking);
        $unavailableReason = $this->profiles->unavailableReason($booking);
        abort_unless($unavailableReason === null, 503, $this->unavailableCode($unavailableReason));
        if (! $this->contracts->allowsRealContract($booking)) {
            abort(409, 'test_booking_contracts_disabled');
        }
        $booking->loadMissing(['client', 'contract.documents']);
        $contract = $booking->contract;
        $version = (int) ($contract?->current_document_version ?? 0);
        $document = $contract?->documents->first(fn ($item) => (int) $item->version === $version);
        abort_unless($contract && $document && $version > 0 && $this->contracts->isDocumentIntegrityValid($document), 409, 'current_contract_document_unavailable');
        abort_unless($document->signature_status !== 'declined' && ! $document->signed_at, 409, 'contract_not_signable');
        abort_unless((int) $document->signer_user_id === (int) $booking->client_id && (int) $booking->client_id === $actorId, 404);

        $bookingState = $this->contracts->state($booking);
        abort_unless($bookingState['eligible'], 409, (string) ($bookingState['reasons'][0] ?? 'contract_not_eligible'));
        $approvedTemplateVersion = $this->contracts->approvedTemplateVersion($booking);
        abort_unless($approvedTemplateVersion !== null
            && hash_equals((string) $approvedTemplateVersion, (string) $contract->template_version)
            && hash_equals((string) $approvedTemplateVersion, (string) $document->template_version), 409, 'approved_template_version_unavailable');

        $document = DB::transaction(function () use ($booking, $contract, $document, $version, $actorId) {
            $locked = EmptyLegContractDocument::query()->whereKey($document->id)->lockForUpdate()->firstOrFail();
            $lockedContract = $locked->contract()->lockForUpdate()->firstOrFail();
            abort_unless((int) $lockedContract->empty_leg_booking_id === (int) $booking->id
                && (int) $lockedContract->current_document_version === $version, 409, 'contract_document_version_changed');
            if (! $locked->docusign_envelope_id) {
                // A stable transaction id makes retries safe even if DocuSign accepted the request
                // but the local process lost its response.
                $locked->forceFill(['failure_code' => null, 'failure_details' => null])->save();
            }

            return $locked;
        }, 3);

        if (! $document->docusign_envelope_id) {
            $absolutePath = $this->pdf->rutaAbsoluta((string) $document->pdf_private_path);
            try {
                $manifest = (array) data_get($document->snapshot, 'signature.signers', []);
                $hasRepresentative = collect($manifest)->contains(fn ($signer) => ($signer['role'] ?? null) === 'representative');
                $envelopeId = $hasRepresentative
                    ? $docuSign->crearEnvelopeEmptyLegs(
                        $absolutePath, $manifest, 'empty-leg-'.$contract->contract_uuid.'-v'.$version,
                        (string) ($document->document_name ?: 'Contrato Empty Legs'),
                    )
                    : $docuSign->crearEnvelopeParaFirmaEmbebida(
                        $absolutePath, (string) ($booking->client?->name ?? 'Cliente'), (string) ($booking->client?->email ?? ''),
                        (string) $booking->client_id, 'empty-leg-'.$contract->contract_uuid.'-v'.$version,
                        (string) ($document->document_name ?: 'Contrato Empty Legs'),
                        (string) ($document->signature_anchor ?: '/sig_empty_leg_client/'), 'Firma de contrato Empty Legs',
                    );
            } finally {
                $this->pdf->limpiarRutaAbsoluta($absolutePath);
            }
            abort_if($envelopeId === '', 502, 'docusign_envelope_not_created');
            DB::transaction(function () use ($document, $envelopeId, $contract, $booking, $actorId, $version): void {
                $locked = EmptyLegContractDocument::query()->whereKey($document->id)->lockForUpdate()->firstOrFail();
                abort_unless((int) $locked->contract_id === (int) $contract->id
                    && (int) $locked->version === $version
                    && (int) $contract->current_document_version === $version, 409, 'contract_document_version_changed');
                if ($locked->docusign_envelope_id && ! hash_equals((string) $locked->docusign_envelope_id, $envelopeId)) {
                    abort(409, 'docusign_envelope_conflict');
                }
                $locked->forceFill(['docusign_envelope_id' => $envelopeId, 'signature_status' => 'sent', 'sent_for_signature_at' => now()])->save();
                $contract->forceFill(['status' => 'sent_for_signature', 'sent_for_signature_at' => now()])->save();
                $manifest = (array) data_get($locked->snapshot, 'signature.signers', []);
                EmptyLegContractEvent::query()->create([
                    'contract_id' => $contract->id, 'empty_leg_booking_id' => $booking->id, 'actor_user_id' => $actorId,
                    'event' => 'signature_envelope_sent', 'from_status' => 'document_available', 'to_status' => 'sent_for_signature',
                    'idempotency_key_hash' => hash('sha256', $envelopeId),
                    'metadata' => ['document_version' => $version, 'envelope_id_hash' => hash('sha256', $envelopeId),
                        'signers' => array_map(fn (array $signer): array => [
                            'role' => $signer['role'], 'recipient_id' => (string) $signer['recipient_id'],
                            'routing_order' => (string) $signer['routing_order'], 'status' => 'created',
                        ], $manifest)],
                ]);
            }, 3);
            $document->refresh();
        }

        $returnUrl = $docuSign->construirReturnUrl((int) $contract->id, '/cliente/empty-legs/contratos', [
            'booking_id' => (int) $booking->id, 'document_version' => $version,
        ]);
        $manifest = (array) data_get($document->snapshot, 'signature.signers', []);
        $clientSigner = collect($manifest)->firstWhere('role', 'client');
        $representativeSigner = collect($manifest)->firstWhere('role', 'representative');
        if ($representativeSigner
            && (int) ($representativeSigner['routing_order'] ?? 0) < (int) ($clientSigner['routing_order'] ?? 0)) {
            $statuses = $docuSign->estadosDestinatariosEmptyLegs((string) $document->docusign_envelope_id);
            $representativeStatus = collect($statuses)->firstWhere('recipient_id', (string) $representativeSigner['recipient_id']);
            if (strtolower((string) ($representativeStatus['status'] ?? '')) !== 'completed') {
                return ['signing_url' => null, 'document_version' => $version, 'signature_status' => $document->signature_status,
                    'waiting_for_representative' => true];
            }
        }
        $url = $docuSign->crearRecipientView(
            (string) $document->docusign_envelope_id,
            (string) ($booking->client?->name ?? 'Cliente'),
            (string) ($booking->client?->email ?? ''),
            (string) $booking->client_id,
            $returnUrl,
            (string) ($clientSigner['recipient_id'] ?? '1'),
        );

        return ['signing_url' => $url, 'document_version' => $version, 'signature_status' => $document->signature_status,
            'waiting_for_representative' => false];
    }

    public function startRepresentative(EmptyLegBooking $booking, EmptyLegContract $contract, int $actorId): array
    {
        abort_unless($this->contracts->allowsRealContract($booking), 409, 'test_booking_contracts_disabled');
        $booking->loadMissing(['client', 'contract.documents']);
        abort_unless($booking->contract && (int) $booking->contract->id === (int) $contract->id, 404);
        $version = (int) $contract->current_document_version;
        $document = $contract->documents->first(fn ($item) => (int) $item->version === $version);
        abort_unless($document && $this->contracts->isDocumentIntegrityValid($document), 409, 'current_contract_document_unavailable');
        abort_unless($document->docusign_envelope_id && ! $document->signed_at, 409, 'contract_envelope_not_ready');
        $manifest = (array) data_get($document->snapshot, 'signature.signers', []);
        $representative = collect($manifest)->firstWhere('role', 'representative');
        abort_unless($representative && (int) ($representative['user_id'] ?? 0) === $actorId, 403, 'contract_representative_not_authorized');
        $actor = Usuario::query()->findOrFail($actorId);
        abort_unless($actor->role === Usuario::ROLE_ADMIN && $actor->status === 'active' && $actor->hasVerifiedEmail(), 403, 'contract_representative_not_authorized');
        abort_unless(hash_equals(strtolower((string) ($representative['email'] ?? '')), strtolower((string) $actor->email)), 403, 'contract_representative_identity_mismatch');
        abort_unless(hash_equals((string) $contract->template_version, (string) $document->template_version), 409, 'contract_template_version_mismatch');
        $template = \App\Modelos\EmptyLegContractTemplate::query()->where('version', $contract->template_version)->first();
        abort_unless($template && $this->contracts->isTemplateIntegrityValid($template), 409, 'contract_template_integrity_invalid');
        abort_unless((int) data_get($template->company_snapshot, 'authorized_representative_user_id', 0) === $actorId, 403, 'contract_representative_not_authorized');

        $scope = (bool) $booking->is_test ? 'test' : 'live';
        $client = collect($manifest)->firstWhere('role', 'client');
        abort_unless($client, 409, 'contract_client_signer_missing');
        $representativeOrder = (int) ($representative['routing_order'] ?? 0);
        $clientOrder = (int) ($client['routing_order'] ?? 0);
        abort_unless($representativeOrder > 0 && $clientOrder > 0, 409, 'contract_signer_order_invalid');
        $profile = $this->profiles->forBooking($booking);
        $reason = $this->profiles->unavailableReason($booking);
        abort_unless($reason === null, 503, $this->unavailableCode($reason));
        $statuses = $profile->estadosDestinatariosEmptyLegs((string) $document->docusign_envelope_id);
        $repStatus = strtolower((string) (collect($statuses)->firstWhere('recipient_id', (string) $representative['recipient_id'])['status'] ?? ''));
        $clientStatus = strtolower((string) (collect($statuses)->firstWhere('recipient_id', (string) $client['recipient_id'])['status'] ?? ''));
        abort_unless($repStatus !== 'completed' && ! in_array($repStatus, ['declined', 'voided', 'expired'], true), 409, 'representative_signature_not_pending');
        abort_unless($representativeOrder < $clientOrder || $clientStatus === 'completed', 409, 'contract_signature_order_not_ready');

        $returnUrl = $profile->construirReturnUrl((int) $contract->id, '/admin/empty-legs/contratos', [
            'booking_id' => (int) $booking->id, 'document_version' => $version, 'signer' => 'representative',
        ]);

        return ['signing_url' => $profile->crearRecipientView((string) $document->docusign_envelope_id,
            (string) $actor->name, (string) $actor->email, (string) $actor->id, $returnUrl,
            (string) $representative['recipient_id']), 'document_version' => $version, 'scope' => $scope];
    }

    public function handle(string $envelopeId, string $status, array $payload, string $expectedScope): array
    {
        abort_unless(in_array($expectedScope, ['test', 'live'], true), 404, 'EMPTY_LEG_DOCUSIGN_SCOPE_INVALID');
        $document = EmptyLegContractDocument::query()->where('docusign_envelope_id', $envelopeId)->first();
        if (! $document) return ['matched' => false];
        $contract = $document->contract()->with(['booking.client'])->firstOrFail();
        $booking = $contract->booking;
        $actualScope = (bool) $booking->is_test ? 'test' : 'live';
        abort_unless(hash_equals($actualScope, $expectedScope), 409, 'EMPTY_LEG_DOCUSIGN_SCOPE_MISMATCH');
        $docuSign = $this->profiles->forBooking($booking);
        $unavailableReason = $this->profiles->unavailableReason($booking);
        abort_unless($unavailableReason === null, 503, $this->unavailableCode($unavailableReason));

        // SIM messages are notifications, not contractual evidence. Resolve effective state
        // from the persisted profile's DocuSign account before changing local state.
        $event = strtolower(trim((string) data_get($payload, 'event', '')));
        $isRecipientEvent = in_array($event, ['recipient-completed', 'recipient-declined'], true);
        $remoteStatus = strtolower(trim($docuSign->obtenerEstadoEnvelope($envelopeId)));
        abort_unless(in_array($remoteStatus, ['created', 'sent', 'delivered', 'completed', 'declined', 'voided', 'expired'], true),
            409, 'DOCUSIGN_ENVELOPE_STATUS_UNAVAILABLE');

        $manifest = (array) data_get($document->snapshot, 'signature.signers', []);
        $actualStatuses = [];
        if ($isRecipientEvent || count($manifest) > 1) {
            $actualStatuses = $docuSign->estadosDestinatariosEmptyLegs($envelopeId);
        }
        if ($isRecipientEvent) {
            $recipientId = trim((string) data_get($payload, 'data.recipientId', ''));
            $expectedRecipient = collect($manifest)->firstWhere('recipient_id', $recipientId);
            abort_unless($recipientId !== '' && $expectedRecipient !== null, 409, 'DOCUSIGN_RECIPIENT_IDENTITY_MISMATCH');
            $actualRecipient = collect($actualStatuses)->firstWhere('recipient_id', $recipientId);
            abort_unless($actualRecipient !== null, 409, 'DOCUSIGN_RECIPIENT_STATUS_UNAVAILABLE');

            // A recipient event is accepted as signing progress only after the API confirms
            // that recipient's actual state. The body itself never marks anyone signed.
            if ($event === 'recipient-declined' && strtolower((string) ($actualRecipient['status'] ?? '')) === 'declined') {
                $remoteStatus = 'declined';
            }
        }
        $status = $remoteStatus;
        $isCurrent = (int) $contract->current_document_version === (int) $document->version;

        if ($this->isStatusRegression((string) $document->signature_status, $status)) {
            return ['matched' => true, 'signature_verified' => false, 'stale_event_ignored' => true];
        }

        if ($status === 'completed' && $this->contracts->isDocumentIntegrityValid($document, true)) {
            return ['matched' => true, 'signature_verified' => $isCurrent, 'duplicate' => true];
        }

        if ($status === 'completed') {
            $manifest = (array) data_get($document->snapshot, 'signature.signers', []);
            $hasRepresentative = collect($manifest)->contains(fn ($signer) => ($signer['role'] ?? null) === 'representative');
            $verified = $hasRepresentative
                ? $docuSign->verificarEnvelopeEmptyLegsCompletado($envelopeId, $manifest)
                : ((string) ($booking->client?->email ?? '') !== '' && (int) $document->signer_user_id === (int) $booking->client_id
                    && $docuSign->verificarEnvelopeCompletado($envelopeId, (string) $booking->client->email, (string) $booking->client_id));
            if (! $verified && $hasRepresentative) {
                $partialStates = array_map(function (array $expected) use ($actualStatuses): array {
                    $actual = collect($actualStatuses)->firstWhere('recipient_id', (string) ($expected['recipient_id'] ?? ''));

                    return ['role' => (string) ($expected['role'] ?? ''), 'recipient_id' => (string) ($expected['recipient_id'] ?? ''),
                        'status' => (string) ($actual['status'] ?? 'unknown')];
                }, $manifest);
                if (count($partialStates) === count($manifest)
                    && collect($partialStates)->contains(fn (array $signer): bool => $signer['status'] !== 'completed')) {
                    $this->recordSignerStatuses($document, $contract, $booking, $partialStates, 'signing', null, $payload);

                    return ['matched' => true, 'signature_verified' => false, 'partial' => true,
                        'review_required' => true, 'signature_progress' => $this->signerProgress($partialStates, 'review_required')];
                }
            }
            abort_unless($verified, 409, 'DOCUSIGN_SIGNER_VERIFICATION_FAILED');
            $content = $docuSign->descargarPdfCombinado($envelopeId);
            abort_unless(str_starts_with($content, '%PDF-'), 502, 'DOCUSIGN_SIGNED_PDF_INVALID');
            $path = sprintf('contracts/empty-legs/%s/%s/v%d/signed_%s.pdf', $actualScope, $contract->contract_uuid, $document->version, Str::random(16));
            $this->storePrivate($path, $content);
            DB::transaction(function () use ($document, $contract, $booking, $path, $content, $isCurrent, $payload): void {
                $lockedContract = $contract->newQuery()->whereKey($contract->id)->lockForUpdate()->firstOrFail();
                $locked = EmptyLegContractDocument::query()->whereKey($document->id)->lockForUpdate()->firstOrFail();
                if ((int) $lockedContract->current_document_version === (int) $locked->version && $isCurrent) {
                    $locked->forceFill(['signature_status' => 'completed', 'signed_at' => now(), 'signed_pdf_private_path' => $path, 'signed_pdf_sha256' => hash('sha256', $content)])->save();
                    $lockedContract->forceFill(['status' => 'signed', 'signed_at' => now()])->save();
                } else {
                    $locked->forceFill(['signature_status' => 'completed', 'signed_at' => now(), 'signed_pdf_private_path' => $path, 'signed_pdf_sha256' => hash('sha256', $content)])->save();
                }
                EmptyLegContractEvent::query()->create([
                    'contract_id' => $lockedContract->id, 'empty_leg_booking_id' => $booking->id, 'event' => $isCurrent ? 'signature_verified' : 'stale_signature_ignored',
                    'from_status' => 'sent_for_signature', 'to_status' => $isCurrent ? 'signed' : $lockedContract->status,
                    'metadata' => ['document_version' => $locked->version, 'envelope_id_hash' => hash('sha256', (string) $locked->docusign_envelope_id), 'webhook_event' => data_get($payload, 'event'),
                        'required_roles' => (array) data_get($locked->snapshot, 'signature.required_roles', ['client']),
                        'all_required_signers_completed' => true,
                        'correlation' => $this->correlationEvidence($payload),
                        'signers' => array_map(fn (array $signer): array => [
                            'role' => $signer['role'], 'recipient_id' => (string) $signer['recipient_id'], 'status' => 'completed',
                        ], (array) data_get($locked->snapshot, 'signature.signers', []))],
                ]);
            }, 3);

            return ['matched' => true, 'signature_verified' => $isCurrent];
        }

        $declineReason = $status === 'declined'
            ? $this->declineReason($payload)
            : null;
        $signerStatuses = [];
        if ($manifest !== []) {
            if ($actualStatuses === []) $actualStatuses = $docuSign->estadosDestinatariosEmptyLegs($envelopeId);
            foreach ($manifest as $expected) {
                $actual = collect($actualStatuses)->firstWhere('recipient_id', (string) $expected['recipient_id']);
                $signerStatuses[] = ['role' => $expected['role'], 'recipient_id' => (string) $expected['recipient_id'], 'status' => (string) ($actual['status'] ?? 'unknown')];
            }
        }
        $this->recordSignerStatuses($document, $contract, $booking, $signerStatuses, $status, $declineReason, $payload);

        return ['matched' => true, 'signature_verified' => false,
            'signature_progress' => $this->signerProgress($signerStatuses, $status)];
    }

    private function recordSignerStatuses(EmptyLegContractDocument $document, $contract, EmptyLegBooking $booking, array $signerStatuses, string $status, ?string $declineReason = null, array $payload = []): void
    {
        DB::transaction(function () use ($document, $contract, $booking, $signerStatuses, $status, $declineReason, $payload): void {
            $locked = EmptyLegContractDocument::query()->whereKey($document->id)->lockForUpdate()->firstOrFail();
            if ($locked->signature_status === 'completed') return;
            $idempotencyHash = hash('sha256', implode('|', [
                (string) $locked->docusign_envelope_id, (string) $locked->version, $status,
                json_encode($signerStatuses, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]));
            if (EmptyLegContractEvent::query()->where('idempotency_key_hash', $idempotencyHash)->exists()) return;

            $locked->forceFill(['signature_status' => $status])->save();
            $isCurrent = (int) $contract->current_document_version === (int) $locked->version;
            if ($isCurrent && $status === 'declined') $contract->forceFill(['status' => 'declined'])->save();
            if ($isCurrent && $status === 'voided') $contract->forceFill(['status' => 'voided', 'cancelled_at' => now()])->save();
            EmptyLegContractEvent::query()->create([
                'contract_id' => $contract->id, 'empty_leg_booking_id' => $booking->id,
                'event' => $status === 'declined' ? 'signature_declined' : 'signature_status_updated',
                'idempotency_key_hash' => $idempotencyHash,
                'from_status' => 'sent_for_signature', 'to_status' => $status,
                'reason_code' => $declineReason ? mb_substr($declineReason, 0, 80) : ($status === 'declined' ? 'docusign_declined' : null),
                'metadata' => ['document_version' => (int) $locked->version, 'decline_reason' => $declineReason,
                    'signers' => $signerStatuses ?: null,
                    'signer_progress' => $this->signerProgress($signerStatuses, $status),
                    'envelope_id_hash' => hash('sha256', (string) $locked->docusign_envelope_id),
                    'correlation' => $this->correlationEvidence($payload)],
            ]);
        }, 3);
    }

    /** @return array<string, string> Human-readable progress by required signer role. */
    private function signerProgress(array $signerStatuses, string $envelopeStatus): array
    {
        $progress = [];
        foreach ($signerStatuses as $signer) {
            $role = (string) ($signer['role'] ?? '');
            if (! in_array($role, ['client', 'representative'], true)) continue;
            $actual = strtolower((string) ($signer['status'] ?? 'unknown'));
            $progress[$role] = match ($actual) {
                'completed', 'signed' => $role.'_signed',
                'declined' => 'contract_declined',
                default => $role.'_pending_signature',
            };
        }
        $progress['contract'] = match ($envelopeStatus) {
            'completed' => 'both_signers_completed',
            'declined' => 'contract_declined',
            'voided', 'expired' => 'contract_voided',
            'review_required' => 'review_required',
            default => 'signature_in_progress',
        };

        return $progress;
    }

    private function correlationEvidence(array $payload): array
    {
        return array_filter([
            'event' => data_get($payload, 'event'),
            'event_id' => data_get($payload, 'eventId') ?? data_get($payload, 'data.eventId'),
            'configuration_id' => data_get($payload, 'configurationId'),
            'recipient_id' => data_get($payload, 'data.recipientId'),
            'retry_count' => data_get($payload, 'retryCount'),
            'generated_at' => data_get($payload, 'generatedDateTime'),
            'api_version' => data_get($payload, 'apiVersion'),
        ], static fn ($value): bool => $value !== null && $value !== '');
    }

    private function storePrivate(string $path, string $content): void
    {
        foreach (['charter_private', 'private'] as $diskName) {
            try {
                $disk = \Illuminate\Support\Facades\Storage::disk($diskName);
                if ($disk->put($path, $content, ['visibility' => 'private'])) return;
            } catch (\Throwable) { /* try the next configured private disk */ }
        }
        throw new RuntimeException('No fue posible guardar el documento Empty Legs firmado.');
    }

    private function declineReason(array $payload): ?string
    {
        foreach ([
            'data.envelopeSummary.declinedReason', 'data.declinedReason',
            'data.reason', 'envelopeSummary.declinedReason', 'reason',
        ] as $key) {
            $value = trim((string) data_get($payload, $key, ''));
            if ($value !== '') return mb_substr($value, 0, 500);
        }

        return null;
    }

    private function isStatusRegression(string $current, string $incoming): bool
    {
        $current = strtolower(trim($current));
        $incoming = strtolower(trim($incoming));
        if ($current === $incoming) return false;
        if (in_array($current, ['completed', 'declined', 'voided', 'expired'], true)) return true;

        $rank = ['not_started' => 0, 'created' => 1, 'sent' => 2, 'delivered' => 3, 'signing' => 4, 'signed' => 4, 'completed' => 5,
            'declined' => 5, 'voided' => 5, 'expired' => 5];

        return isset($rank[$current], $rank[$incoming]) && $rank[$incoming] < $rank[$current];
    }

    private function unavailableCode(?string $reason): string
    {
        return match ($reason) {
            'docusign_test_webhook_unavailable' => 'EMPTY_LEG_DOCUSIGN_TEST_WEBHOOK_UNAVAILABLE',
            'docusign_live_webhook_unavailable' => 'EMPTY_LEG_DOCUSIGN_LIVE_WEBHOOK_UNAVAILABLE',
            'docusign_test_unavailable' => 'EMPTY_LEG_DOCUSIGN_TEST_UNAVAILABLE',
            'docusign_live_unavailable' => 'EMPTY_LEG_DOCUSIGN_LIVE_UNAVAILABLE',
            default => 'EMPTY_LEG_DOCUSIGN_UNAVAILABLE',
        };
    }
}
