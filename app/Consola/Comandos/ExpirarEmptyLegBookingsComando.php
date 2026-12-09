<?php

namespace App\Consola\Comandos;

use App\Servicios\EmptyLegs\EmptyLegBookingService;
use Illuminate\Console\Command;

class ExpirarEmptyLegBookingsComando extends Command
{
    protected $signature = 'skygroup:expire-empty-leg-bookings';

    protected $description = 'Expira apartados de Empty Legs y libera sus ventanas cuando corresponde';

    public function handle(EmptyLegBookingService $bookings): int
    {
        $this->info('Apartados expirados: '.$bookings->expire());

        return self::SUCCESS;
    }
}
