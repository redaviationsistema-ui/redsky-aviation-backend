<?php

namespace App\Modelos;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmptyLegFinancialException extends Model
{
    protected $fillable = [
        'booking_id', 'payment_attempt_id', 'stripe_payment_intent_id', 'exception_type',
        'status', 'amount_minor', 'currency', 'code', 'details', 'resolved_at', 'resolved_by_user_id', 'resolution_note',
    ];

    protected $dateFormat = 'Y-m-d H:i:sP';

    protected function casts(): array
    {
        return ['details' => 'array', 'amount_minor' => 'integer', 'resolved_at' => 'immutable_datetime'];
    }

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(EmptyLegPaymentAttempt::class, 'payment_attempt_id');
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(EmptyLegBooking::class, 'booking_id');
    }
}
