<?php

namespace App\Modelos;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CharterNotificationOutboxEvent extends Model
{
    protected $table = 'charter_notification_outbox';

    protected $fillable = [
        'event_uuid', 'transition_uuid', 'event_type', 'flight_request_id', 'recipient_user_id',
        'idempotency_key', 'payload', 'status', 'attempts', 'occurred_at', 'available_at',
        'processed_at', 'last_error_code',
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

    public function deliveries(): HasMany
    {
        return $this->hasMany(CharterNotificationDelivery::class, 'outbox_event_id');
    }
}
