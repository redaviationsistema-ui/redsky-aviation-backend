<?php

namespace Tests\Support;

use App\Modelos\Aeronave;
use App\Modelos\Aeropuerto;
use App\Modelos\EmptyLeg;
use App\Modelos\Proveedor;
use App\Modelos\Usuario;
use App\Servicios\EmptyLegs\EmptyLegService;
use Illuminate\Support\Str;

trait EmptyLegBookingFixtures
{
    protected function provider(): Proveedor
    {
        return Proveedor::factory()->create([
            'status' => 'active',
            'operator_status' => 'active',
            'approval_status' => 'approved',
            'admin_validation_status' => 'approved',
        ]);
    }

    protected function leg(int $seats = 3, int $deposit = 50, int $price = 245000): EmptyLeg
    {
        $provider = $this->provider();
        [$origin, $destination] = collect([[19.43, -99.07], [20.53, -103.31]])->map(function (array $coords) {
            return Aeropuerto::query()->create([
                'icao' => strtoupper(Str::random(4)),
                'name' => 'Test airport',
                'latitude' => $coords[0],
                'longitude' => $coords[1],
                'status' => 'active',
            ]);
        });
        $aircraft = Aeronave::factory()->create([
            'provider_id' => $provider->id, 'capacity' => 6, 'range_km' => 4000,
            'registration' => 'XA-'.Str::upper(Str::random(8)),
            'base_airport_id' => $origin->id, 'base_airport' => $origin->icao,
            'approved_at' => now(), 'status' => 'active',
        ]);

        return app(EmptyLegService::class)->save($provider->id, null, [
            'aircraft_id' => $aircraft->id,
            'origin_airport_id' => $origin->id,
            'destination_airport_id' => $destination->id,
            'departure_at' => now('UTC')->addDay()->toISOString(),
            'arrival_at' => now('UTC')->addDay()->addHours(2)->toISOString(),
            'booking_deadline_at' => now('UTC')->addHours(20)->toISOString(),
            'offered_seats' => $seats,
            'price_per_seat_minor' => $price,
            'currency' => 'MXN',
            'deposit_percent' => $deposit,
        ]);
    }

    protected function client(): Usuario
    {
        return Usuario::factory()->create(['role' => 'client']);
    }
}
