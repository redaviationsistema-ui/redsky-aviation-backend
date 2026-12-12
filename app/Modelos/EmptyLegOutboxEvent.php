<?php

namespace App\Modelos;

use Illuminate\Database\Eloquent\Model;

class EmptyLegOutboxEvent extends Model
{
    protected $table = 'empty_leg_event_outbox';

    protected $fillable = [
        'event_uuid', 'event_type', 'aggregate_type', 'aggregate_id', 'idempotency_key',
        'payload', 'status', 'attempts', 'occurred_at', 'available_at', 'processed_at', 'last_error',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'attempts' => 'integer',
            'occurred_at' => 'immutable_datetime',
            'available_at' => 'immutable_datetime',
            'processed_at' => 'immutable_datetime',
        ];
    }
}
