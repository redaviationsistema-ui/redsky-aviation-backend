<?php

namespace App\Servicios\EmptyLegs;

use App\Enumeraciones\EmptyLegBookingStatus as Status;
use App\Modelos\EmptyLegPublication;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;

class EmptyLegInventory
{
    public function withCounts(Builder $query, DateTimeInterface $now): Builder
    {
        return $query->withSum(['bookings as held_seats' => fn (Builder $bookings) => $bookings
            ->where('status', Status::Held->value)->where('expires_at', '>', $now->format('Y-m-d H:i:sP'))], 'quantity')
            ->withSum(['bookings as confirmed_seats' => fn (Builder $bookings) => $bookings
                ->where('status', Status::Confirmed->value)], 'quantity');
    }

    public function snapshot(EmptyLegPublication $publication, DateTimeInterface $now): array
    {
        $counts = $this->withCounts(EmptyLegPublication::query(), $now)->findOrFail($publication->id);

        return $this->fromCounts($counts);
    }

    public function fromCounts(EmptyLegPublication $publication): array
    {
        $held = (int) $publication->held_seats;
        $confirmed = (int) $publication->confirmed_seats;

        return [
            'held_seats' => $held,
            'confirmed_seats' => $confirmed,
            'available_seats' => max(0, $publication->offered_seats - $held - $confirmed),
        ];
    }
}
