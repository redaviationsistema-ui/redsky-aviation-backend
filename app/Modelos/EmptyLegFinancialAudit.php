<?php

namespace App\Modelos;

use Illuminate\Database\Eloquent\Model;

class EmptyLegFinancialAudit extends Model
{
    protected $fillable = ['correlation_id', 'actor_user_id', 'action', 'resource_type', 'resource_id', 'booking_id',
        'payment_attempt_id', 'refund_id', 'reason', 'before_state', 'after_state', 'result'];

    protected function casts(): array
    {
        return ['before_state' => 'array', 'after_state' => 'array'];
    }
}
