<?php

namespace App\Enumeraciones;

enum EmptyLegBookingStatus: string
{
    case Held = 'held';
    case Expired = 'expired';
    case Cancelled = 'cancelled';
    case Confirmed = 'confirmed';
    case Completed = 'completed';
}
