<?php

namespace App\Modelos;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmptyLegContractTestAuthorization extends Model
{
    protected $fillable = [
        'empty_leg_booking_id', 'authorized_by_user_id', 'template_version', 'status', 'reason', 'authorized_at', 'expires_at',
        'revoked_by_user_id', 'revoked_at', 'revoked_reason', 'ip_address', 'user_agent',
    ];

    protected function casts(): array
    {
        return ['authorized_at' => 'immutable_datetime', 'expires_at' => 'immutable_datetime', 'revoked_at' => 'immutable_datetime'];
    }

    public function booking(): BelongsTo { return $this->belongsTo(EmptyLegBooking::class, 'empty_leg_booking_id'); }
    public function authorizedBy(): BelongsTo { return $this->belongsTo(Usuario::class, 'authorized_by_user_id'); }
    public function revokedBy(): BelongsTo { return $this->belongsTo(Usuario::class, 'revoked_by_user_id'); }
}
