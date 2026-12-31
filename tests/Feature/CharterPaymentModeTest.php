<?php

namespace Tests\Feature;

use App\Modelos\Aeronave;
use App\Modelos\CharterPaymentOperation;
use App\Modelos\CharterTestPaymentAuthorization;
use App\Modelos\ContratoReserva;
use App\Modelos\Cotizacion;
use App\Modelos\Pago;
use App\Modelos\Proveedor;
use App\Modelos\Reserva;
use App\Modelos\SolicitudVuelo;
use App\Modelos\TokenApi;
use App\Modelos\Usuario;
use App\Servicios\Pagos\CharterPaymentWebhookService;
use App\Servicios\Reservas\CommercialSnapshotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\TestCase;

class CharterPaymentModeTest extends TestCase
{
    use RefreshDatabase;

    public function test_stripe_test_mode_does_not_restrict_normal_charter_request_creation(): void
    {
        $this->seed();
        $client = Usuario::factory()->create(['role' => 'client', 'status' => 'active']);
        $this->makeCommercialAccessActive($client);
        config(['charter_payments.mode' => 'test', 'charter_payments.test_payments_enabled' => true]);

        $response = $this->withToken(TokenApi::issue($client))->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/client/flight-requests', [
                'origin' => 'MMMX', 'destination' => 'MMTO',
                'departure_datetime' => now()->addDays(8)->setTime(10, 0)->toISOString(),
                'passengers' => 2, 'trip_type' => 'one_way',
            ])->assertCreated();

        $flight = SolicitudVuelo::query()->findOrFail($response->json('flight_request.id'));
        self::assertFalse((bool) $flight->is_test);
        self::assertSame(0, CharterTestPaymentAuthorization::query()->where('user_id', $client->id)->count());
        self::assertSame(0, Proveedor::query()->where('is_test', true)->count());
        self::assertSame(0, Aeronave::query()->where('is_test', true)->count());
    }

    #[RunInSeparateProcess]
    public function test_authorized_test_checkout_and_webhook_record_simulation_without_settling_normal_reservation(): void
    {
        $this->seed();
        $client = Usuario::factory()->create(['role' => 'client', 'status' => 'active', 'email' => 'stripe-test-client@example.test']);
        $admin = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        CharterTestPaymentAuthorization::query()->create([
            'user_id' => $client->id, 'authorized_by' => $admin->id, 'active' => true,
            'reason' => 'Stripe TEST payment authorization', 'authorized_at' => now(),
        ]);
        $provider = Proveedor::factory()->create(['approval_status' => 'approved', 'status' => 'active']);
        $aircraft = Aeronave::factory()->create(['provider_id' => $provider->id, 'status' => 'active']);
        $flight = SolicitudVuelo::query()->create([
            'client_id' => $client->id, 'assigned_provider_id' => $provider->id,
            'assigned_aircraft_id' => $aircraft->id, 'assigned_aircraft_model' => $aircraft->model,
            'origin' => 'MMMX', 'destination' => 'MMUN', 'departure_datetime' => now()->addDays(4)->setTime(10, 0),
            'departure_date' => now()->addDays(4)->format('Y-m-d'), 'departure_time' => '10:00',
            'passengers' => 2, 'trip_type' => 'one_way', 'final_price' => 15000,
            'currency' => 'USD', 'status' => 'reserved', 'payment_status' => 'pending',
            'pricing_context' => ['flight_cost' => 15000, 'total_amount' => 15990, 'selected_card_price' => 15990],
        ]);
        $quote = Cotizacion::query()->create([
            'flight_request_id' => $flight->id, 'provider_id' => $provider->id, 'aircraft_id' => $aircraft->id,
            'subtotal' => 15000, 'taxes' => 0, 'fees' => 990, 'total' => 15990,
            'currency' => 'USD', 'status' => 'accepted', 'expires_at' => now()->addDay(),
        ]);
        $reservation = Reserva::query()->create([
            'client_id' => $client->id, 'provider_id' => $provider->id, 'aircraft_id' => $aircraft->id,
            'flight_request_id' => $flight->id, 'quote_id' => $quote->id,
            'reservation_code' => 'PV-STRIPE-TEST-REAL', 'status' => 'pending_payment',
            'total_amount' => 15990, 'currency' => 'USD',
        ]);
        $reservation = app(CommercialSnapshotService::class)->persistIfMissing($reservation);
        ContratoReserva::query()->create([
            'reservation_id' => $reservation->id, 'contract_code' => 'CTR-STRIPE-TEST-REAL',
            'status' => 'completed', 'docusign_status' => 'completed', 'completed_at' => now(),
            'signed_at' => now(), 'docusign_envelope_id' => 'existing-signed-envelope-test-fixture',
            'client_user_id' => $client->id, 'signer_name' => $client->name, 'signer_email' => $client->email,
            'terms_snapshot' => [...$reservation->commercial_snapshot,
                'commercial_snapshot_hash' => $reservation->commercial_snapshot_hash],
        ]);
        $reservation->refresh();
        $flight->refresh();
        config([
            'charter_payments.mode' => 'test', 'charter_payments.payment_writes_enabled' => true,
            'charter_payments.test_payments_enabled' => true, 'charter_payments.live_payments_enabled' => false,
            'services.stripe.test_secret' => 'sk_test_charter_mode',
            'services.stripe.test_publishable' => 'pk_test_chartermode',
            'services.stripe.test_webhook_secret' => 'whsec_charter_mode',
            'services.stripe.test_webhook_secret_mode' => 'test',
        ]);
        $token = TokenApi::issue($client);
        $metadata = null;
        $sessionAlias = Mockery::mock('alias:Stripe\\Checkout\\Session');
        $sessionAlias->shouldReceive('create')->once()->andReturnUsing(function (array $parameters) use (&$metadata) {
            $metadata = (object) $parameters['metadata'];
            return (object) [
                'id' => 'cs_test_charter_mode', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_charter_mode',
                'amount_total' => 1599000, 'currency' => 'usd', 'livemode' => false,
                'metadata' => $metadata,
            ];
        });

        $this->withToken($token)->postJson('/api/v1/cliente/stripe/checkout/create', [
            'flight_request_id' => $flight->id, 'contact_email' => $client->email,
            'success_url' => 'https://example.test/checkout/success',
            'cancel_url' => 'https://example.test/checkout/cancel',
        ])->assertOk()->assertJsonPath('payment_mode', 'test')
            ->assertJsonPath('is_test_payment', true);

        $operation = CharterPaymentOperation::query()->where('reservation_id', $reservation->id)->firstOrFail();
        $payment = Pago::query()->where('reservation_id', $reservation->id)->firstOrFail();
        self::assertSame('test', $operation->stripe_mode);
        self::assertFalse($operation->livemode);
        self::assertSame('pending_payment', $reservation->fresh()->status);
        self::assertSame('pending', $flight->fresh()->payment_status);
        self::assertSame('cs_test_charter_mode', $flight->fresh()->stripe_checkout_session_id);
        self::assertSame('stripe_checkout', $flight->fresh()->payment_method);
        self::assertFalse((bool) $reservation->fresh()->is_test);
        self::assertFalse((bool) $flight->fresh()->is_test);
        self::assertSame('pending', $payment->status);

        $event = (object) [
            'id' => 'cs_test_charter_mode', 'payment_intent' => 'pi_test_charter_mode',
            'payment_status' => 'paid', 'status' => 'complete', 'amount_total' => 1599000,
            'currency' => 'usd', 'livemode' => false, 'metadata' => $metadata,
        ];
        self::assertTrue(app(CharterPaymentWebhookService::class)->handle(
            'checkout.session.completed', $event, 'evt_test_charter_mode', 'test', false,
        ));
        $operation->refresh();
        $payment->refresh();
        self::assertSame('succeeded', $operation->state);
        self::assertSame('simulated_success', data_get($operation->response_payload, 'test_result.result'));
        self::assertSame('pending', $payment->status);
        self::assertSame('simulated_success', data_get($payment->gateway_response, 'stripe_test_result.result'));
        self::assertSame('pending_payment', $reservation->fresh()->status);
        self::assertSame('pending', $flight->fresh()->payment_status);
        $this->assertDatabaseMissing('commissions', ['reservation_id' => $reservation->id]);

        $this->withToken($token)->getJson('/api/v1/cliente/stripe/checkout/success?session_id=cs_test_charter_mode&reservation_id='.$reservation->id.'&flight_request_id='.$flight->id)
            ->assertOk()
            ->assertJsonPath('payment_mode', 'test')
            ->assertJsonPath('test_payment_status', 'succeeded')
            ->assertJsonPath('payment_status', 'pending');
        self::assertSame('pending_payment', $reservation->fresh()->status);
        self::assertSame('pending', $flight->fresh()->payment_status);
    }

    private function makeCommercialAccessActive(Usuario $client): void
    {
        $this->withToken(TokenApi::issue($client))->postJson('/api/v1/subscriptions/start-trial')->assertCreated();
        $client->refresh();
    }
}
