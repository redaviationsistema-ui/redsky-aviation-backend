<?php

namespace App\Modelos;

use App\Enumeraciones\EmptyLegPublicationStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EmptyLegPublication extends Model
{
    protected $fillable = ['offered_seats', 'price_per_seat_minor', 'currency', 'deposit_percent', 'booking_deadline_at'];

    protected $attributes = ['status' => 'draft', 'deposit_percent' => 50];

    protected $dateFormat = 'Y-m-d H:i:sP';

    protected function casts(): array
    {
        return [
            'status' => EmptyLegPublicationStatus::class,
            'offered_seats' => 'integer',
            'price_per_seat_minor' => 'integer',
            'deposit_percent' => 'integer',
            'booking_deadline_at' => 'immutable_datetime',
            'published_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'archived_at' => 'immutable_datetime',
            'is_test' => 'boolean',
        ];
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(EmptyLegBooking::class, 'publication_id');
    }

    public function emptyLeg(): BelongsTo
    {
        return $this->belongsTo(EmptyLeg::class);
    }
}
