<?php

namespace App\Modelos;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmptyLegContractEvent extends Model
{
    public $timestamps = false;

    protected $fillable = ['contract_id', 'empty_leg_booking_id', 'actor_user_id', 'event', 'from_status', 'to_status', 'reason_code', 'idempotency_key_hash', 'metadata', 'created_at'];

    protected function casts(): array
    {
        return ['metadata' => 'array', 'created_at' => 'immutable_datetime'];
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(EmptyLegContract::class, 'contract_id');
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(EmptyLegBooking::class, 'empty_leg_booking_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'actor_user_id');
    }
}
