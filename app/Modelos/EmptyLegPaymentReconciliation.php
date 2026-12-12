<?php

namespace App\Modelos;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmptyLegPaymentReconciliation extends Model
{
    protected $fillable = [
        'payment_attempt_id', 'stripe_event_id', 'stripe_event_type', 'stripe_object_id',
        'source', 'status', 'outcome_code', 'payload_sha256', 'processed_at',
    ];

    protected $dateFormat = 'Y-m-d H:i:sP';

    protected function casts(): array
    {
        return ['processed_at' => 'immutable_datetime'];
    }

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(EmptyLegPaymentAttempt::class, 'payment_attempt_id');
    }
}
