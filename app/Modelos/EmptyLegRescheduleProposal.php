<?php

namespace App\Modelos;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmptyLegRescheduleProposal extends Model
{
    protected $table = 'empty_leg_reschedule_proposals';

    protected $fillable = [
        'uuid', 'booking_id', 'created_by_user_id', 'original_departure_at', 'original_arrival_at',
        'proposed_departure_at', 'proposed_arrival_at', 'reason', 'status', 'decided_by_user_id', 'decided_at',
    ];

    protected function casts(): array
    {
        return [
            'original_departure_at' => 'immutable_datetime', 'original_arrival_at' => 'immutable_datetime',
            'proposed_departure_at' => 'immutable_datetime', 'proposed_arrival_at' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
        ];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(EmptyLegBooking::class, 'booking_id');
    }
}
