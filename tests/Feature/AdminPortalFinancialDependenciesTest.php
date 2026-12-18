<?php

namespace Tests\Feature;

use App\Modelos\Aeronave;
use App\Modelos\ContratoReserva;
use App\Modelos\Cotizacion;
use App\Modelos\Proveedor;
use App\Modelos\Reserva;
use App\Modelos\SolicitudVuelo;
use App\Modelos\Usuario;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

class AdminPortalFinancialDependenciesTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_contracts_and_quotes_lists_are_available_with_empty_data(): void
    {
        $this->seed();
        $token = $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@privateflights.test',
            'password' => 'password',
        ])->assertOk()->json('token');

        $this->withToken($token)->getJson('/api/v1/admin/contracts')->assertOk();
        $this->withToken($token)->getJson('/api/v1/admin/quotes')->assertOk();
    }

    public function test_admin_contracts_and_quotes_lists_are_available_with_charter_records(): void
    {
        $this->seed();
        $token = $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@privateflights.test',
            'password' => 'password',
        ])->assertOk()->json('token');

        $client = Usuario::factory()->create(['role' => 'client', 'status' => 'active']);
        $client->roles()->detach();
        $provider = Proveedor::factory()->create();
        $aircraft = Aeronave::factory()->create(['provider_id' => $provider->id]);
        $flight = SolicitudVuelo::factory()->create(['client_id' => $client->id]);
        $quote = Cotizacion::factory()->create([
            'flight_request_id' => $flight->id,
            'provider_id' => $provider->id,
            'aircraft_id' => $aircraft->id,
        ]);
        $reservation = Reserva::query()->create([
            'client_id' => $client->id,
            'provider_id' => $provider->id,
            'aircraft_id' => $aircraft->id,
            'flight_request_id' => $flight->id,
            'quote_id' => $quote->id,
            'reservation_code' => 'PHASE-G-ADMIN-PORTAL',
            'status' => 'pending_payment',
            'total_amount' => 12100,
            'currency' => 'USD',
        ]);
        ContratoReserva::query()->create([
            'reservation_id' => $reservation->id,
            'contract_code' => 'CTR-PHASE-G-ADMIN-PORTAL',
            'status' => 'generated',
            'generated_at' => now(),
        ]);

        $this->withToken($token)->getJson('/api/v1/admin/contracts')
            ->assertOk()->assertJsonPath('contracts.data.0.reservation.id', $reservation->id);
        $this->withToken($token)->getJson('/api/v1/admin/quotes')
            ->assertOk()->assertJsonPath('quotes.data.0.id', $quote->id);
    }
}
