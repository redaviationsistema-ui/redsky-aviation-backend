<?php

namespace App\Modelos;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EmptyLegContract extends Model
{
    protected $fillable = ['empty_leg_booking_id', 'contract_uuid', 'status', 'template_version', 'current_document_version', 'snapshot', 'failure_code', 'failure_details', 'generated_at', 'sent_for_signature_at', 'signed_at', 'cancelled_at'];

    protected function casts(): array
    {
        return ['snapshot' => 'array', 'failure_details' => 'array', 'generated_at' => 'immutable_datetime', 'sent_for_signature_at' => 'immutable_datetime', 'signed_at' => 'immutable_datetime', 'cancelled_at' => 'immutable_datetime'];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(EmptyLegBooking::class, 'empty_leg_booking_id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(EmptyLegContractDocument::class, 'contract_id')->orderByDesc('version');
    }

    public function events(): HasMany
    {
        return $this->hasMany(EmptyLegContractEvent::class, 'contract_id');
    }
}
