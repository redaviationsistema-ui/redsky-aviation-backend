<?php

namespace App\Modelos;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmptyLegContractDocument extends Model
{
    protected $fillable = ['contract_id', 'version', 'template_version', 'snapshot', 'snapshot_sha256', 'pdf_private_path', 'pdf_sha256', 'docusign_envelope_id', 'document_name', 'docusign_template_id', 'signature_anchor', 'signer_user_id', 'signature_status', 'signed_pdf_private_path', 'signed_pdf_sha256', 'failure_code', 'failure_details', 'generated_at', 'sent_for_signature_at', 'signed_at'];

    protected function casts(): array
    {
        return ['snapshot' => 'array', 'failure_details' => 'array', 'generated_at' => 'immutable_datetime', 'sent_for_signature_at' => 'immutable_datetime', 'signed_at' => 'immutable_datetime'];
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(EmptyLegContract::class, 'contract_id');
    }
}
