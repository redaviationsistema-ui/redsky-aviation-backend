<?php

namespace Tests\Feature;

use App\Modelos\Aeronave;
use App\Modelos\Aeropuerto;
use App\Modelos\Proveedor;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AircraftSearchBaseAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_monterrey_search_excludes_ambiguous_legacy_base_and_includes_explicit_heavy_jet(): void
    {
        $monterrey = $this->airport('MMMY', 'MTY', 'Monterrey', 25.7785, -100.107);
        $this->airport('MMAN', 'NTR', 'Monterrey', 25.8656, -100.237);
        $this->airport('MMUN', 'CUN', 'Cancún', 21.0365, -86.8771);
        $this->airport('MMQT', 'QRO', 'Santiago de Querétaro', 20.6173, -100.1857);

        $provider = Proveedor::factory()->create([
            'approval_status' => 'approved',
            'admin_validation_status' => 'approved',
            'status' => 'active',
            'operator_status' => 'active',
        ]);
        $shared = [
            'provider_id' => $provider->id,
            'status' => 'active',
            'approved_at' => now()->subDay(),
            'billing_status' => 'active',
            'subscription_status' => 'active',
            'range_km' => 6500,
            'speed_kmh' => 775,
            'coverage' => 'NACIONALES',
        ];
        $gulfstream = Aeronave::factory()->create($shared + [
            'id' => 315,
            'model' => 'Gulfstream G-IV',
            'category' => 'Heavy Jet',
            'registration' => 'N450MB',
            'capacity' => 13,
            'hourly_rate' => 7000,
            'base_airport' => 'MONTERREY',
        ]);
        $hawker = Aeronave::factory()->create($shared + [
            'id' => 295,
            'model' => 'Hawker 400',
            'category' => 'Light Jet',
            'capacity' => 7,
            'hourly_rate' => 4500,
            'base_airport' => '  SANTIAGO    DE QUERETARO  ',
        ]);

        $departure = now()->addDays(15)->setTime(10, 0);
        $payload = [
            'origin' => 'MMMY',
            'destination' => 'MMUN',
            'passengers' => 7,
            'departure_datetime' => $departure->toIso8601String(),
        ];
        $endpoint = '/api/v1/client/quotes/preview';

        $this->postJson($endpoint, $payload)->assertOk()
            ->assertJsonPath('matches.0.aircraft_id', $hawker->id)
            ->assertJsonPath('matches.0.requires_repositioning', true);

        $gulfstream->update(['base_airport_id' => $monterrey->id, 'base_airport' => 'MMAN']);

        $this->postJson($endpoint, $payload)->assertOk()
            ->assertJsonCount(1, 'matches')
            ->assertJsonPath('matches.0.aircraft_id', $gulfstream->id)
            ->assertJsonPath('matches.0.based_at_origin', true)
            ->assertJsonPath('matches.0.aircraft_base_airport.id', $monterrey->id);
    }

    public function test_foreign_key_rejects_a_missing_base_airport(): void
    {
        $aircraft = Aeronave::factory()->create();
        $this->expectException(QueryException::class);
        DB::table('aircraft')->where('id', $aircraft->id)->update(['base_airport_id' => 999999]);
    }

    private function airport(string $icao, string $iata, string $city, float $latitude, float $longitude): Aeropuerto
    {
        return Aeropuerto::query()->create([
            'icao' => $icao,
            'iata' => $iata,
            'name' => $icao,
            'city' => $city,
            'country' => 'Mexico',
            'latitude' => $latitude,
            'longitude' => $longitude,
            'status' => 'active',
        ]);
    }
}
