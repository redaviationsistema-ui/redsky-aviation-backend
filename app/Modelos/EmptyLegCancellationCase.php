<?php

namespace App\Modelos;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmptyLegCancellationCase extends Model
{
    protected $fillable = [
        'uuid', 'booking_id', 'contract_id', 'payment_attempt_id', 'refund_policy_id', 'refund_id',
        'financial_scope', 'status', 'contract_rejection_reason', 'cancellation_reason',
        'proposed_amount_minor', 'approved_amount_minor', 'currency', 'request_idempotency_hash',
        'requested_by_user_id', 'authorized_by_user_id', 'authorization_reference', 'requested_at',
        'authorized_at', 'refund_requested_at', 'refund_completed_at', 'cancelled_at', 'seat_released_at',
    ];

    protected function casts(): array
    {
        return [
            'proposed_amount_minor' => 'integer', 'approved_amount_minor' => 'integer',
            'requested_at' => 'immutable_datetime', 'authorized_at' => 'immutable_datetime',
            'refund_requested_at' => 'immutable_datetime', 'refund_completed_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime', 'seat_released_at' => 'immutable_datetime',
        ];
    }

    public function booking(): BelongsTo { return $this->belongsTo(EmptyLegBooking::class, 'booking_id'); }
    public function contract(): BelongsTo { return $this->belongsTo(EmptyLegContract::class, 'contract_id'); }
    public function attempt(): BelongsTo { return $this->belongsTo(EmptyLegPaymentAttempt::class, 'payment_attempt_id'); }
    public function policy(): BelongsTo { return $this->belongsTo(EmptyLegRefundPolicy::class, 'refund_policy_id'); }
    public function refund(): BelongsTo { return $this->belongsTo(EmptyLegRefund::class, 'refund_id'); }
    public function requester(): BelongsTo { return $this->belongsTo(Usuario::class, 'requested_by_user_id'); }
    public function authorizer(): BelongsTo { return $this->belongsTo(Usuario::class, 'authorized_by_user_id'); }
}
