<?php

namespace App\Servicios\EmptyLegs;

use App\Modelos\EmptyLegBooking;
use App\Modelos\EmptyLegContractEvent;

final class EmptyLegContractSignatureVerifier
{
    public function __construct(private readonly EmptyLegContractService $contracts) {}

    public function isVerified(EmptyLegBooking $booking): bool
    {
        $booking->loadMissing('contract.documents');
        $contract = $booking->contract;
        $version = (int) ($contract?->current_document_version ?? 0);
        if (! $contract || $contract->status !== 'signed' || ! $contract->signed_at || $version < 1) {
            return false;
        }

        $document = $contract->documents->first(fn ($item) => (int) $item->version === $version);
        $documentScope = data_get($document?->snapshot, 'document.financial_scope');
        if ($document === null
            || ! in_array($document->signature_status, ['signed', 'completed'], true)
            || $document->signed_at === null
            || blank($document->docusign_envelope_id)
            || (int) $document->signer_user_id !== (int) $booking->client_id
            || ($documentScope !== null && ! hash_equals((bool) $booking->is_test ? 'test' : 'live', (string) $documentScope))
            || ! $this->contracts->isDocumentIntegrityValid($document, true)) {
            return false;
        }

        $requiredRoles = array_values((array) data_get($contract->snapshot, 'signature.required_roles', []));
        if (in_array('representative', $requiredRoles, true)) {
            $event = EmptyLegContractEvent::query()->where('contract_id', $contract->id)
                ->where('event', 'signature_verified')
                ->whereJsonContains('metadata->document_version', $version)
                ->latest('created_at')->first();
            $verifiedRoles = array_values(array_unique(array_map(
                fn (array $signer): string => (string) ($signer['role'] ?? ''),
                (array) data_get($event?->metadata, 'signers', [])
            )));
            sort($requiredRoles);
            sort($verifiedRoles);

            return (bool) data_get($event?->metadata, 'all_required_signers_completed', false)
                && $requiredRoles === $verifiedRoles;
        }

        return $document !== null
            && in_array($document->signature_status, ['signed', 'completed'], true)
            && $document->signed_at !== null
            && filled($document->docusign_envelope_id)
            && (int) $document->signer_user_id === (int) $booking->client_id;
    }
}
