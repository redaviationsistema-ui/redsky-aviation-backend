<?php

namespace App\Modelos;

use Illuminate\Database\Eloquent\Model;

class EmptyLegNotificationDelivery extends Model
{
    protected $table = 'empty_leg_notification_deliveries';

    protected $fillable = [
        'event_uuid', 'recipient_user_id', 'channel', 'device_uuid', 'delivery_key', 'status',
        'attempts', 'available_at', 'sent_at', 'last_error_code',
    ];

    protected function casts(): array
    {
        return [
            'recipient_user_id' => 'integer',
            'attempts' => 'integer',
            'available_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
        ];
    }
}
