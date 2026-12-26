<?php

namespace Tests\Feature;

use App\Enumeraciones\EmptyLegPublicationStatus;
use App\Http\Controladores\StripeWebhookControlador;
use App\Modelos\EmptyLegBooking;
use App\Modelos\EmptyLegPaymentAttempt;
use App\Modelos\EmptyLegRefund;
use App\Modelos\Reserva;
use App\Modelos\SolicitudVuelo;
use App\Modelos\TokenApi;
use App\Modelos\Usuario;
use App\Servicios\EmptyLegs\EmptyLegPaymentGateway;
use App\Servicios\EmptyLegs\EmptyLegPaymentWebhookService;
use App\Servicios\EmptyLegs\EmptyLegService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EmptyLegBookingFixtures;
use Tests\Support\FakeEmptyLegPaymentGateway;
use Tests\Support\FinancialPermissionTestSupport;
use Tests\TestCase;

class EmptyLegFinancialPhase6DTest extends TestCase
{
    use DatabaseTransactions;
    use EmptyLegBookingFixtures;
    use FinancialPermissionTestSupport;

    private FakeEmptyLegPaymentGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL required.');
        }
        config(['app.env' => 'testing', 'empty_legs.bookings_enabled' => true, 'empty_legs.payments_enabled' => true,
            'empty_legs.live_payments_enabled' => true, 'empty_legs.balance_due_days' => 30,
            'services.stripe.secret' => 'sk_live_6dFakeOnly', 'services.stripe.publishable' => 'pk_live_6dFakeOnly',
            'services.stripe.webhook_secret' => 'whsec_live_6d_fake_only', 'services.stripe.test_secret' => 'sk_test_6dFakeOnly',
            'services.stripe.webhook_secret_mode' => 'live', 'services.stripe.test_webhook_secret_mode' => 'test',
            'services.stripe.test_publishable' => 'pk_test_6dFakeOnly', 'services.stripe.test_webhook_secret' => 'whsec_test_6d_fake_only']);
        $this->gateway = new FakeEmptyLegPaymentGateway;
        $this->app->instance(EmptyLegPaymentGateway::class, $this->gateway);
    }

    public function test_financial_admin_refund_is_partial_idempotent_audited_and_capped(): void
    {
        [$booking, $attempt, $client] = $this->paidBooking();
        $admin = Usuario::factory()->create(['role' => 'admin']);
        $this->grantAllEmptyLegPermissions($admin);
        config(['empty_legs.financial_admin_user_ids' => [$admin->id]]);
        $token = TokenApi::issue($admin);
        $path = '/api/v1/admin/empty-leg-payments/'.$attempt->uuid.'/refunds';
        $headers = ['Authorization' => 'Bearer '.$token, 'Idempotency-Key' => 'refund-phase6d-001'];

        $first = $this->postJson($path, ['amount_minor' => 25000, 'reason' => 'Reembolso parcial autorizado por finanzas'], $headers)
            ->assertStatus(202)->assertJsonPath('refund.status', 'succeeded')->assertJsonPath('refund.amount_minor', 25000);
        $this->postJson($path, ['amount_minor' => 25000, 'reason' => 'Reembolso parcial autorizado por finanzas'], $headers)
            ->assertStatus(202)->assertJsonPath('refund.id', $first->json('refund.id'));
        $this->postJson($path, ['amount_minor' => 26000, 'reason' => 'Reembolso parcial autorizado por finanzas'], $headers)->assertConflict();
        $this->postJson($path, ['amount_minor' => 100000, 'reason' => 'Importe excedente debe rechazarse'],
            ['Authorization' => 'Bearer '.$token, 'Idempotency-Key' => 'refund-phase6d-002'])->assertUnprocessable();
        $this->assertSame(25000, (int) $booking->fresh()->refunded_minor);
        $this->assertDatabaseCount('empty_leg_refunds', 1);
        $this->assertDatabaseHas('empty_leg_financial_audits', ['actor_user_id' => $admin->id, 'action' => 'refund.requested', 'result' => 'success']);
        $this->assertDatabaseHas('empty_leg_financial_audits', ['actor_user_id' => $admin->id, 'action' => 'refund.reconciled']);
        $leg = $booking->publication->emptyLeg;
        $this->withToken($token)->getJson('/api/v1/admin/empty-leg-refunds?provider_id='.$leg->provider_id
            .'&publication_id='.$booking->publication_id.'&currency=MXN&refund_status=succeeded&per_page=1')->assertOk()
            ->assertJsonPath('refunds.total', 1)->assertJsonPath('refunds.per_page', 1);
        $this->getJson('/api/v1/admin/empty-leg-payments?provider_id='.$leg->provider_id.'&financial_status=partially_refunded'
            .'&currency=MXN&purpose=deposit&payment_status=succeeded&per_page=1')->assertOk()
            ->assertJsonPath('payments.total', 1);
    }

    public function test_admin_without_financial_permission_cannot_write_and_providers_are_scoped(): void
    {
        [$booking, $attempt] = $this->paidBooking();
        $admin = Usuario::factory()->create(['role' => 'admin']);
        config(['empty_legs.financial_admin_user_ids' => [$admin->id]]);
        config(['empty_legs.financial_admin_user_ids' => []]);
        $this->withToken(TokenApi::issue($admin))->postJson('/api/v1/admin/empty-leg-payments/'.$attempt->uuid.'/refunds',
            ['amount_minor' => 1000, 'reason' => 'Sin permiso no debe procesarse'], ['Idempotency-Key' => 'refund-phase6d-denied'])->assertForbidden();
        $this->assertDatabaseCount('empty_leg_refunds', 0);

        $providerUser = $booking->publication->emptyLeg->provider->user;
        $this->withToken(TokenApi::issue($providerUser))->getJson('/api/v1/operator/empty-leg-bookings/'.$booking->id.'/payments')->assertOk();
        $foreignDraft = $this->leg(2);
        $foreignLeg = app(EmptyLegService::class)->transition($foreignDraft->provider_id, $foreignDraft->id, EmptyLegPublicationStatus::Published, null);
        $foreignClient = $this->client();
        $foreignBooking = $this->withToken(TokenApi::issue($foreignClient))->postJson('/api/v1/client/empty-legs/'.$foreignLeg->id.'/bookings',
            ['quantity' => 1], ['Idempotency-Key' => 'phase6d-foreign-'.Str::uuid()])->assertCreated()->json('booking.id');
        $this->withToken(TokenApi::issue($providerUser));
        $this->getJson('/api/v1/operator/empty-leg-bookings/'.$foreignBooking.'/payments')->assertNotFound();
        $this->getJson('/api/v1/operator/empty-legs/financial-summary')->assertOk();
    }

    public function test_recovery_returns_only_existing_actionable_secret_without_creating_intent(): void
    {
        [$booking, $attempt, $client] = $this->unpaidAttempt();
        $intent = $this->gateway->retrievePaymentIntent((string) $attempt->stripe_payment_intent_id);
        $intent->status = 'requires_action';
        app(EmptyLegPaymentWebhookService::class)->applyIntent($intent, 'payment_intent.requires_action', 'evt_6d_requires_action', now('UTC')->timestamp, 'test');
        $attempt->refresh();
        $url = '/api/v1/client/empty-leg-bookings/'.$booking->id.'/payments/'.$attempt->uuid.'/recover';
        $response = $this->withToken(TokenApi::issue($client))->postJson($url)->assertOk()
            ->assertJsonPath('client_secret', $intent->client_secret)->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame(1, count($this->gateway->intents));
        $this->assertNull($response->json('payment.stripe_payment_intent_id'));
        $otherClient = $this->client();
        $this->withToken(TokenApi::issue($otherClient))->postJson($url)->assertNotFound();
    }

    public function test_admin_summary_separates_currency_and_reconcile_does_not_create_or_expose_secret(): void
    {
        $before = DB::table('empty_leg_bookings')->selectRaw('currency, count(*) as booking_count, coalesce(sum(paid_minor), 0) as received_minor')
            ->groupBy('currency')->get()->keyBy('currency');
        [$booking, $attempt] = $this->paidBooking();
        $admin = Usuario::factory()->create(['role' => 'admin']);
        $this->grantAllEmptyLegPermissions($admin);
        config(['empty_legs.financial_admin_user_ids' => [$admin->id]]);
        $this->withToken(TokenApi::issue($admin))->getJson('/api/v1/admin/empty-legs/financial-summary')->assertOk()
            ->assertJsonPath('currencies.MXN.booking_count', (int) ($before->get('MXN')->booking_count ?? 0) + 1)
            ->assertJsonPath('currencies.USD.booking_count', (int) ($before->get('USD')->booking_count ?? 0))
            ->assertJsonPath('currencies.MXN.received_minor', (int) ($before->get('MXN')->received_minor ?? 0) + 122500);
        $intentCount = count($this->gateway->intents);
        $this->postJson('/api/v1/admin/empty-leg-payments/'.$attempt->uuid.'/reconcile')->assertOk()
            ->assertJsonMissingPath('payment.client_secret')->assertJsonMissingPath('payment.stripe_payment_intent_id');
        $this->assertSame($intentCount, count($this->gateway->intents));
    }

    public function test_charter_payment_received_after_empty_leg_takes_window_is_recorded_as_open_exception(): void
    {
        $leg = $this->leg(2);
        $leg = app(EmptyLegService::class)->transition($leg->provider_id, $leg->id, EmptyLegPublicationStatus::Published, null);
        $client = $this->client();
        $this->withToken(TokenApi::issue($client))->postJson('/api/v1/client/empty-legs/'.$leg->id.'/bookings', ['quantity' => 1],
            ['Idempotency-Key' => 'phase6d-charter-conflict-hold-'.Str::uuid()])->assertCreated();

        $start = $leg->departure_at->setTimezone(config('app.timezone'));
        $end = $leg->arrival_at->setTimezone(config('app.timezone'));
        $flight = SolicitudVuelo::query()->create(['client_id' => $client->id, 'origin' => $leg->originAirport->icao,
            'destination' => $leg->destinationAirport->icao, 'departure_datetime' => $start, 'return_datetime' => $end,
            'passengers' => 1, 'trip_type' => 'one_way', 'assigned_aircraft_id' => $leg->aircraft_id,
            'assigned_provider_id' => $leg->provider_id, 'status' => 'quoted', 'currency' => 'MXN']);
        $reservation = Reserva::query()->create(['client_id' => $client->id, 'flight_request_id' => $flight->id,
            'provider_id' => $leg->provider_id, 'aircraft_id' => $leg->aircraft_id, 'reservation_code' => '6D-'.Str::random(12),
            'status' => 'pending_payment', 'total_amount' => 100, 'currency' => 'MXN']);
        $intent = (object) ['id' => 'pi_test_charter_received_'.Str::random(8), 'status' => 'succeeded', 'amount' => 10000,
            'amount_received' => 10000, 'currency' => 'mxn', 'livemode' => false, 'created' => now('UTC')->timestamp,
            'metadata' => (object) ['flight_request_id' => (string) $flight->id, 'client_id' => (string) $client->id]];

        $method = new \ReflectionMethod(StripeWebhookControlador::class, 'handlePaymentIntentSucceeded');
        $method->setAccessible(true);
        $method->invoke(app(StripeWebhookControlador::class), $intent);

        $this->assertDatabaseHas('payments', ['reservation_id' => $reservation->id, 'stripe_payment_intent_id' => $intent->id,
            'status' => 'paid', 'failure_reason' => 'charter_payment_received_availability_conflict']);
        $this->assertDatabaseHas('charter_payment_exceptions', ['reservation_id' => $reservation->id,
            'stripe_payment_intent_id' => $intent->id, 'status' => 'open', 'amount_minor' => 10000,
            'code' => 'aircraft_availability_conflict_after_external_payment']);
        $this->assertSame('payment_review_required', $reservation->fresh()->status);
        $this->assertSame('paid', $flight->fresh()->payment_status);
        $this->assertDatabaseMissing('aircraft_availability_blocks', ['reservation_id' => $reservation->id]);
        $this->assertSame(1, $leg->protection()->where('status', 'held')->count());

        $checkoutFlight = SolicitudVuelo::query()->create(['client_id' => $client->id, 'origin' => $leg->originAirport->icao,
            'destination' => $leg->destinationAirport->icao, 'departure_datetime' => $start, 'return_datetime' => $end,
            'passengers' => 1, 'trip_type' => 'one_way', 'assigned_aircraft_id' => $leg->aircraft_id,
            'assigned_provider_id' => $leg->provider_id, 'status' => 'quoted', 'currency' => 'MXN']);
        $checkoutReservation = Reserva::query()->create(['client_id' => $client->id, 'flight_request_id' => $checkoutFlight->id,
            'provider_id' => $leg->provider_id, 'aircraft_id' => $leg->aircraft_id,
            'reservation_code' => '6D-'.Str::random(12), 'status' => 'pending_payment', 'total_amount' => 100, 'currency' => 'MXN']);
        $session = (object) ['id' => 'cs_test_charter_received_'.Str::random(8), 'payment_status' => 'paid',
            'amount_total' => 10000, 'currency' => 'mxn', 'payment_intent' => 'pi_test_checkout_received_'.Str::random(8),
            'metadata' => (object) ['flight_request_id' => (string) $checkoutFlight->id, 'client_id' => (string) $client->id]];
        $checkoutHandler = new \ReflectionMethod(StripeWebhookControlador::class, 'handleCheckoutCompleted');
        $checkoutHandler->setAccessible(true);
        $checkoutHandler->invoke(app(StripeWebhookControlador::class), $session);
        $this->assertDatabaseHas('payments', ['reservation_id' => $checkoutReservation->id,
            'stripe_payment_intent_id' => $session->payment_intent, 'stripe_checkout_session_id' => $session->id,
            'status' => 'paid', 'failure_reason' => 'charter_payment_received_availability_conflict']);
        $this->assertDatabaseHas('charter_payment_exceptions', ['stripe_payment_intent_id' => $session->payment_intent,
            'reservation_id' => $checkoutReservation->id, 'status' => 'open']);
        $this->assertSame('payment_review_required', $checkoutReservation->fresh()->status);
        $this->assertDatabaseMissing('aircraft_availability_blocks', ['reservation_id' => $checkoutReservation->id]);
    }

    public function test_refund_reconciliation_never_creates_and_unmatched_webhook_is_not_attached_to_latest(): void
    {
        [$booking, $attempt] = $this->paidBooking();
        $admin = Usuario::factory()->create(['role' => 'admin']);
        $this->grantAllEmptyLegPermissions($admin);
        config(['empty_legs.financial_admin_user_ids' => [$admin->id]]);
        $row = EmptyLegRefund::query()->create(['uuid' => (string) Str::uuid(),
            'payment_attempt_id' => $attempt->id, 'booking_id' => $booking->id, 'amount_minor' => 10000,
            'currency' => $attempt->currency, 'status' => 'processing', 'reason' => 'admin_requested',
            'reason_details' => 'Pending test obligation', 'stripe_idempotency_key' => 'reconcile-only-'.Str::uuid(),
            'requested_at' => now('UTC')]);
        $this->withToken(TokenApi::issue($admin))->postJson('/api/v1/admin/empty-leg-refunds/'.$row->uuid.'/reconcile')->assertOk()
            ->assertJsonPath('outcome', 'not_found_review_required');
        $this->assertSame(0, count($this->gateway->refunds));
        $this->assertDatabaseHas('empty_leg_financial_exceptions', ['payment_attempt_id' => $attempt->id,
            'exception_type' => 'refund_reconciliation', 'status' => 'open']);

        $remote = (object) ['id' => 're_unmatched_'.Str::random(8), 'payment_intent' => $attempt->stripe_payment_intent_id,
            'amount' => 10000, 'currency' => strtolower($attempt->currency), 'status' => 'succeeded', 'metadata' => (object) []];
        app(EmptyLegPaymentWebhookService::class)->applyRefund($remote, 'evt_unmatched_refund_'.Str::uuid(), 'refund.updated', 'test');
        $this->assertDatabaseMissing('empty_leg_refunds', ['stripe_refund_id' => $remote->id]);
        $this->assertDatabaseHas('empty_leg_financial_exceptions', ['payment_attempt_id' => $attempt->id,
            'exception_type' => 'unmatched_refund', 'status' => 'open']);
        $this->withToken(TokenApi::issue($admin))->getJson('/api/v1/admin/empty-leg-financial-exceptions?exception_status=open'
            .'&exception_type=unmatched_refund&currency=MXN&per_page=1')->assertOk()->assertJsonPath('exceptions.total', 1);
        $this->assertSame($row->uuid, $row->fresh()->uuid);
    }

    private function paidBooking(): array
    {
        [$booking, $attempt, $client] = $this->unpaidAttempt();
        $intent = $this->succeed($attempt);
        app(EmptyLegPaymentWebhookService::class)->applyIntent($intent, 'payment_intent.succeeded', 'evt_paid_'.Str::uuid(), now('UTC')->timestamp, 'test');

        return [$booking->fresh(), $attempt->fresh(), $client];
    }

    private function unpaidAttempt(): array
    {
        $leg = $this->leg(3, 50, 245000);
        $leg = app(EmptyLegService::class)->transition($leg->provider_id, $leg->id, EmptyLegPublicationStatus::Published, null);
        $client = $this->client();
        $token = TokenApi::issue($client);
        $bookingId = $this->withToken($token)->postJson('/api/v1/client/empty-legs/'.$leg->id.'/bookings', ['quantity' => 1],
            ['Idempotency-Key' => 'phase6d-hold-'.Str::uuid()])->assertCreated()->json('booking.id');
        $booking = EmptyLegBooking::query()->with('publication.emptyLeg.provider.user')->findOrFail($bookingId);
        $this->withToken($token)->putJson('/api/v1/client/empty-leg-bookings/'.$bookingId.'/passengers',
            ['passengers' => [['full_name' => 'Test Passenger']]])->assertOk();
        $this->acceptSyntheticTerms($booking);
        $this->withToken($token)->postJson('/api/v1/client/empty-leg-bookings/'.$bookingId.'/payment-intents', ['purpose' => 'deposit'],
            ['Idempotency-Key' => 'phase6d-payment-'.Str::uuid()])->assertCreated();
        $attempt = EmptyLegPaymentAttempt::query()->where('booking_id', $bookingId)->firstOrFail();

        return [$booking, $attempt, $client];
    }

    private function succeed(EmptyLegPaymentAttempt $attempt): object
    {
        $intent = $this->gateway->retrievePaymentIntent((string) $attempt->stripe_payment_intent_id);
        $intent->status = 'succeeded';
        $intent->amount_received = (int) $attempt->amount_requested_minor;

        return $intent;
    }
}
