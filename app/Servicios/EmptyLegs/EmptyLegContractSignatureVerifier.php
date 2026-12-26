<?php

namespace App\Servicios\EmptyLegs;

use App\Modelos\EmptyLegBooking;

final class EmptyLegContractSignatureVerifier
{
    public function isVerified(EmptyLegBooking $booking): bool
    {
        $booking->loadMissing('contract.documents');
        $contract = $booking->contract;
        $version = (int) ($contract?->current_document_version ?? 0);
        if (! $contract || $contract->status !== 'signed' || ! $contract->signed_at || $version < 1) {
            return false;
        }

        $document = $contract->documents->first(fn ($item) => (int) $item->version === $version);

        return $document !== null
            && in_array($document->signature_status, ['signed', 'completed'], true)
            && $document->signed_at !== null
            && filled($document->docusign_envelope_id)
            && (int) $document->signer_user_id === (int) $booking->client_id;
    }
}
