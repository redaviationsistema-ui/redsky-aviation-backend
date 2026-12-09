<?php

namespace App\Servicios\EmptyLegs;

use App\Modelos\EmptyLegPublication;

class EmptyLegBookingPrice
{
    public function snapshot(EmptyLegPublication $publication, int $quantity): array
    {
        $unit = $publication->price_per_seat_minor;
        $percent = $publication->deposit_percent;

        abort_if(
            $quantity < 1 || $unit < 1 || $unit > intdiv(PHP_INT_MAX, $quantity)
            || $percent < 0 || $percent > 100
            || ! in_array($publication->currency, config('empty_legs.currencies'), true),
            409,
            'Las condiciones comerciales de la publicación no permiten apartar.'
        );

        $total = $unit * $quantity;
        $deposit = intdiv($total, 100) * $percent + intdiv(($total % 100) * $percent + 50, 100);

        return [
            'unit_price_minor' => $unit,
            'currency' => $publication->currency,
            'total_minor' => $total,
            'deposit_percent' => $percent,
            'deposit_minor' => $deposit,
            'balance_minor' => $total - $deposit,
        ];
    }
}
