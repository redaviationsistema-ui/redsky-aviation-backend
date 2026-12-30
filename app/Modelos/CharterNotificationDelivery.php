<?php

namespace App\Modelos;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CharterNotificationDelivery extends Model
{
    protected $table = 'charter_notification_deliveries';

    protected $fillable = [
        'outbox_event_id', 'device_uuid', 'status', 'attempts', 'available_at',
        'sent_at', 'last_error_code',
    ];

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'available_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(CharterNotificationOutboxEvent::class, 'outbox_event_id');
    }
}
