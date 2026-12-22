<?php

namespace App\Modelos;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CharterRefund extends Model
{
    protected $table = 'charter_refunds';
    protected $guarded = [];
    protected $hidden = ['manual_reference_encrypted', 'evidence_path'];

    protected function casts(): array
    {
        return ['provider_evidence' => 'array', 'confirmed_at' => 'datetime', 'manual_reference_encrypted' => 'encrypted', 'livemode' => 'boolean'];
    }

    public function payment(): BelongsTo { return $this->belongsTo(Pago::class, 'payment_id'); }
    public function reservation(): BelongsTo { return $this->belongsTo(Reserva::class, 'reservation_id'); }
    public function requester(): BelongsTo { return $this->belongsTo(Usuario::class, 'requested_by'); }
}
