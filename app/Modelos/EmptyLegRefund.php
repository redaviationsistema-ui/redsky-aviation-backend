<?php

namespace App\Modelos;

use App\Enumeraciones\EmptyLegRefundStatus as Status;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmptyLegRefund extends Model
{
    protected $fillable = [
        'uuid', 'payment_attempt_id', 'booking_id', 'amount_minor', 'currency', 'status',
        'reason', 'stripe_refund_id', 'stripe_idempotency_key', 'failure_code',
        'requested_at', 'refunded_at', 'retry_count', 'next_retry_at',
        'request_idempotency_hash', 'requested_by_user_id', 'reason_details',
    ];

    protected $dateFormat = 'Y-m-d H:i:sP';

    protected function casts(): array
    {
        return [
            'status' => Status::class,
            'amount_minor' => 'integer',
            'retry_count' => 'integer',
            'requested_at' => 'immutable_datetime',
            'refunded_at' => 'immutable_datetime',
            'next_retry_at' => 'immutable_datetime',
        ];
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
