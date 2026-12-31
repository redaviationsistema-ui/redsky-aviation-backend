<?php

namespace Tests\Feature;

use App\Modelos\Aeronave;
use App\Modelos\CharterTestPaymentAuthorization;
use App\Modelos\Proveedor;
use App\Modelos\Reserva;
use App\Modelos\SolicitudVuelo;
use App\Modelos\TokenApi;
use App\Modelos\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\TestCase;

class CharterPaymentModeTest extends TestCase
{
    use RefreshDatabase;

    #[RunInSeparateProcess]
    public function test_test_mode_creates_isolated_request_reservation_contract_and_uses_shared_checkout(): void
    {
        $this->seed();
        $admin = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        $client = Usuario::factory()->create(['role' => 'client', 'status' => 'active']);
        CharterTestPaymentAuthorization::query()->create([
            'user_id' => $client->id, 'authorized_by' => $admin->id, 'active' => true,
            'reason' => 'Authorized Charter TEST account', 'authorized_at' => now(),
        ]);
        $this->makeCommercialAccessActive($client);
        $provider = Proveedor::factory()->create(['approval_status' => 'approved', 'status' => 'active']);
        $source = Aeronave::factory()->create(['provider_id' => $provider->id, 'status' => 'active', 'capacity' => 6]);
        $originalUpdatedAt = $source->updated_at;
        config(['charter_payments.mode' => 'test', 'charter_payments.test_payments_enabled' => true]);
        $token = TokenApi::issue($client);

        $response = $this->withToken($token)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/client/flight-requests', [
                'origin' => 'MMMX', 'destination' => 'MMTO',
                'departure_datetime' => now()->addDays(8)->setTime(10, 0)->toISOString(),
                'passengers' => 2, 'trip_type' => 'one_way', 'aircraft_id' => $source->id,
                'provider_id' => $provider->id,
            ])->assertCreated();

        $flight = SolicitudVuelo::query()->with(['assignedAircraft.provider', 'quotes'])->findOrFail($response->json('flight_request.id'));
        self::assertTrue($flight->is_test);
        self::assertNotSame((int) $source->id, (int) $flight->assigned_aircraft_id);
        self::assertTrue($flight->assignedAircraft->is_test);
        self::assertSame('inactive', strtolower((string) $flight->assignedAircraft->status));
        self::assertTrue($flight->assignedAircraft->provider->is_test);
        self::assertTrue($flight->quotes->firstOrFail()->is_test);
        self::assertSame('TST-CHARTER-'.$source->id, (string) $flight->assignedAircraft->registration);
        self::assertSame($originalUpdatedAt?->toISOString(), $source->fresh()->updated_at?->toISOString());
        self::assertSame(0, Reserva::query()->where('flight_request_id', $flight->id)->count());

        $reservationResponse = $this->withToken($token)->postJson('/api/v1/cliente/reservas', [
            'quote_id' => $flight->quotes->firstOrFail()->id,
        ]);
        $this->assertSame(201, $reservationResponse->status(), json_encode($reservationResponse->json()));
        $reservation = Reserva::query()->with(['flightRequest', 'quote', 'aircraft', 'provider'])->findOrFail(
            $reservationResponse->json('reservation.id') ?? $reservationResponse->json('data.reservation.id')
        );
        self::assertTrue($reservation->is_test);
        self::assertTrue($reservation->flightRequest->is_test);
        self::assertTrue($reservation->quote->is_test);
        self::assertTrue($reservation->aircraft->is_test);
        self::assertTrue($reservation->provider->is_test);
        $this->assertDatabaseMissing('commissions', ['reservation_id' => $reservation->id]);
        $this->withToken($token)->postJson('/api/v1/cliente/reservas/'.$reservation->id.'/contrato/generar', [])
            ->assertOk()->assertJsonPath('contract.terms_snapshot.charter_test_contract.synthetic', true)
            ->assertJsonPath('contract.terms_snapshot.charter_test_contract.commercially_valid', false);

        config(['charter_payments.payment_writes_enabled' => true, 'charter_payments.test_payments_enabled' => true,
            'services.stripe.test_secret' => 'sk_test_charter_mode',
            'services.stripe.test_publishable' => 'pk_test_chartermode',
            'services.stripe.test_webhook_secret' => 'whsec_charter_mode',
            'services.stripe.test_webhook_secret_mode' => 'test']);
        $sessionAlias = Mockery::mock('alias:Stripe\\Checkout\\Session');
        $sessionAlias->shouldReceive('create')->once()->andReturn((object) [
            'id' => 'cs_test_charter_mode', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_charter_mode',
            'amount_total' => (int) round((float) $reservation->total_amount * 100),
            'currency' => strtolower((string) $reservation->currency), 'livemode' => false,
            'metadata' => (object) ['payment_mode' => 'test', 'financial_product' => 'charter_reservation'],
        ]);
        $this->withToken($token)->postJson('/api/v1/cliente/stripe/checkout/create', [
            'flight_request_id' => $flight->id,
            'contact_email' => $client->email,
            'success_url' => 'https://example.test/checkout/success',
            'cancel_url' => 'https://example.test/checkout/cancel',
        ])->assertOk()->assertJsonPath('payment_mode', 'test')
            ->assertJsonPath('reservation_id', $reservation->id);
    }

    public function test_test_mode_rejects_clients_without_active_test_authorization(): void
    {
        $client = Usuario::factory()->create(['role' => 'client', 'status' => 'active']);
        config(['charter_payments.mode' => 'test', 'charter_payments.test_payments_enabled' => true]);
        $this->makeCommercialAccessActive($client);
        $this->withToken(TokenApi::issue($client))->postJson('/api/v1/client/flight-requests', [
            'origin' => 'MMMX', 'destination' => 'MMTO',
            'departure_datetime' => now()->addDays(8)->setTime(10, 0)->toISOString(),
            'passengers' => 2, 'trip_type' => 'one_way',
        ])->assertForbidden()->assertJsonPath('message', 'CHARTER_TEST_ACCOUNT_NOT_AUTHORIZED');
        self::assertSame(0, SolicitudVuelo::query()->count());
    }

    private function makeCommercialAccessActive(Usuario $client): void
    {
        $this->withToken(TokenApi::issue($client))->postJson('/api/v1/subscriptions/start-trial')->assertCreated();
        $client->refresh();
    }
}
