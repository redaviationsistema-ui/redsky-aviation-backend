<?php

namespace App\Modelos;

use App\Enumeraciones\EmptyLegPaymentAttemptStatus as Status;
use App\Enumeraciones\EmptyLegPaymentPurpose as Purpose;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EmptyLegPaymentAttempt extends Model
{
    protected $fillable = [
        'uuid', 'booking_id', 'purpose', 'status', 'currency', 'amount_requested_minor',
        'amount_received_minor', 'stripe_payment_intent_id', 'idempotency_key_hash',
        'amount_received_currency',
        'request_fingerprint', 'stripe_idempotency_key', 'stripe_status', 'failure_code',
        'livemode', 'stripe_created_at', 'paid_at', 'cancelled_at',
        'stripe_mode', 'financial_scope',
    ];

    protected $dateFormat = 'Y-m-d H:i:sP';

    protected function casts(): array
    {
        return [
            'purpose' => Purpose::class,
            'status' => Status::class,
            'amount_requested_minor' => 'integer',
            'amount_received_minor' => 'integer',
            'livemode' => 'boolean',
            'stripe_mode' => 'string',
            'financial_scope' => 'string',
            'stripe_created_at' => 'immutable_datetime',
            'paid_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
        ];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(EmptyLegBooking::class, 'booking_id');
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(EmptyLegRefund::class, 'payment_attempt_id');
    }
}
