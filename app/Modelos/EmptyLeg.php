<?php

namespace App\Modelos;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class EmptyLeg extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'aircraft_id', 'origin_airport_id', 'destination_airport_id',
        'origin_timezone', 'destination_timezone', 'departure_at', 'arrival_at',
    ];

    protected $dateFormat = 'Y-m-d H:i:sP';

    protected function casts(): array
    {
        return [
            'departure_at' => 'immutable_datetime',
            'arrival_at' => 'immutable_datetime',
            'is_test' => 'boolean',
        ];
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class);
    }

    public function aircraft(): BelongsTo
    {
        return $this->belongsTo(Aeronave::class);
    }

    public function originAirport(): BelongsTo
    {
        return $this->belongsTo(Aeropuerto::class);
    }

    public function destinationAirport(): BelongsTo
    {
        return $this->belongsTo(Aeropuerto::class);
    }

    public function protection(): HasOne
    {
        return $this->hasOne(AircraftAvailabilityBlock::class);
    }

    public function publication(): HasOne
    {
        return $this->hasOne(EmptyLegPublication::class);
    }
}
