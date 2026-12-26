<?php

namespace App\Servicios\EmptyLegs;

use App\Modelos\EmptyLegBooking;
use App\Modelos\EmptyLegContractDocument;
use App\Modelos\EmptyLegContractEvent;
use App\Servicios\Contratos\ContratoPdfServicio;
use App\Servicios\Contratos\DocuSignServicio;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class EmptyLegDocuSignService
{
    public function __construct(
        private readonly DocuSignServicio $docuSign,
        private readonly EmptyLegContractService $contracts,
        private readonly ContratoPdfServicio $pdf,
    ) {}

    public function start(EmptyLegBooking $booking, int $actorId): array
    {
        if (! $this->docuSign->estaConfiguradoParaTest()) {
            abort(503, 'EMPTY_LEG_DOCUSIGN_TEST_UNAVAILABLE');
        }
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
        $approvedTemplateVersion = $this->contracts->approvedTemplateVersion();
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
                $envelopeId = $this->docuSign->crearEnvelopeParaFirmaEmbebida(
                    $absolutePath,
                    (string) ($booking->client?->name ?? 'Cliente'),
                    (string) ($booking->client?->email ?? ''),
                    (string) $booking->client_id,
                    'empty-leg-'.$contract->contract_uuid.'-v'.$version,
                    (string) ($document->document_name ?: 'Contrato Empty Legs'),
                    (string) ($document->signature_anchor ?: '/sig_empty_leg_client/'),
                    'Firma de contrato Empty Legs',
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
                EmptyLegContractEvent::query()->create([
                    'contract_id' => $contract->id, 'empty_leg_booking_id' => $booking->id, 'actor_user_id' => $actorId,
                    'event' => 'signature_envelope_sent', 'from_status' => 'document_available', 'to_status' => 'sent_for_signature',
                    'idempotency_key_hash' => hash('sha256', $envelopeId),
                    'metadata' => ['document_version' => $version, 'envelope_id_hash' => hash('sha256', $envelopeId)],
                ]);
            }, 3);
            $document->refresh();
        }

        $returnUrl = $this->docuSign->construirReturnUrl((int) $contract->id, '/cliente/empty-legs/contratos', [
            'booking_id' => (int) $booking->id, 'document_version' => $version,
        ]);
        $url = $this->docuSign->crearRecipientView(
            (string) $document->docusign_envelope_id,
            (string) ($booking->client?->name ?? 'Cliente'),
            (string) ($booking->client?->email ?? ''),
            (string) $booking->client_id,
            $returnUrl,
        );

        return ['signing_url' => $url, 'document_version' => $version, 'signature_status' => $document->signature_status];
    }

    public function handle(string $envelopeId, string $status, array $payload): array
    {
        $document = EmptyLegContractDocument::query()->where('docusign_envelope_id', $envelopeId)->first();
        if (! $document) return ['matched' => false];
        $contract = $document->contract()->with(['booking.client'])->firstOrFail();
        $booking = $contract->booking;
        $isCurrent = (int) $contract->current_document_version === (int) $document->version;

        if ($status === 'completed' && $this->contracts->isDocumentIntegrityValid($document, true)) {
            return ['matched' => true, 'signature_verified' => $isCurrent, 'duplicate' => true];
        }

        if ($status === 'completed') {
            abort_unless($this->docuSign->estaConfiguradoParaTest(), 503, 'EMPTY_LEG_DOCUSIGN_TEST_UNAVAILABLE');
            $email = (string) ($booking->client?->email ?? '');
            abort_unless($email !== '' && (int) $document->signer_user_id === (int) $booking->client_id
                && $this->docuSign->verificarEnvelopeCompletado($envelopeId, $email, (string) $booking->client_id), 409, 'DOCUSIGN_SIGNER_VERIFICATION_FAILED');
            $content = $this->docuSign->descargarPdfCombinado($envelopeId);
            abort_unless(str_starts_with($content, '%PDF-'), 502, 'DOCUSIGN_SIGNED_PDF_INVALID');
            $path = sprintf('contracts/empty-legs/%s/v%d/signed_%s.pdf', $contract->contract_uuid, $document->version, Str::random(16));
            $this->storePrivate($path, $content);
            DB::transaction(function () use ($document, $contract, $booking, $path, $content, $isCurrent): void {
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
                    'metadata' => ['document_version' => $locked->version, 'envelope_id_hash' => hash('sha256', (string) $locked->docusign_envelope_id), 'webhook_event' => data_get($payload, 'event')],
                ]);
            }, 3);

            return ['matched' => true, 'signature_verified' => $isCurrent];
        }

        $declineReason = $status === 'declined'
            ? $this->declineReason($payload)
            : null;
        DB::transaction(function () use ($document, $contract, $booking, $status, $isCurrent, $declineReason): void {
            $locked = EmptyLegContractDocument::query()->whereKey($document->id)->lockForUpdate()->firstOrFail();
            if ($locked->signature_status === 'completed') return;
            $locked->forceFill(['signature_status' => $status])->save();
            if ($isCurrent && $status === 'declined') $contract->forceFill(['status' => 'declined'])->save();
            EmptyLegContractEvent::query()->create([
                'contract_id' => $contract->id, 'empty_leg_booking_id' => $booking->id, 'event' => $status === 'declined' ? 'signature_declined' : 'signature_status_updated',
                'from_status' => 'sent_for_signature', 'to_status' => $status,
                'reason_code' => $declineReason ? mb_substr($declineReason, 0, 80) : ($status === 'declined' ? 'docusign_declined' : null),
                'metadata' => ['document_version' => $document->version, 'decline_reason' => $declineReason],
            ]);
        }, 3);

        return ['matched' => true, 'signature_verified' => false];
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
}
