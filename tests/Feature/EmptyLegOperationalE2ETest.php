<?php

namespace Tests\Feature;

use App\Enumeraciones\EmptyLegBookingStatus;
use App\Enumeraciones\EmptyLegFinancialStatus;
use App\Enumeraciones\EmptyLegPublicationStatus;
use App\Modelos\AircraftAvailabilityBlock;
use App\Modelos\EmptyLeg;
use App\Modelos\EmptyLegBooking;
use App\Modelos\EmptyLegPaymentAttempt;
use App\Modelos\TokenApi;
use App\Modelos\Usuario;
use App\Servicios\EmptyLegs\EmptyLegPaymentGateway;
use App\Servicios\EmptyLegs\EmptyLegPaymentWebhookService;
use App\Servicios\EmptyLegs\EmptyLegService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EmptyLegBookingFixtures;
use Tests\Support\FakeEmptyLegPaymentGateway;
use Tests\TestCase;

class EmptyLegOperationalE2ETest extends TestCase
{
    use DatabaseTransactions;
    use EmptyLegBookingFixtures;

    private FakeEmptyLegPaymentGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires PostgreSQL with Empty Leg operational migrations.');
        }
        config([
            'app.env' => 'testing',
            'empty_legs.bookings_enabled' => true,
            'empty_legs.payments_enabled' => true,
            'empty_legs.live_payments_enabled' => true,
            'empty_legs.balance_due_days' => 30,
            'services.stripe.secret' => 'sk_live_8a3LocalOnly',
            'services.stripe.publishable' => 'pk_live_8a3LocalOnly',
            'services.stripe.webhook_secret' => 'whsec_live_8a3_local_only',
            'services.stripe.webhook_secret_mode' => 'live',
        ]);
        $this->gateway = new FakeEmptyLegPaymentGateway;
        $this->app->instance(EmptyLegPaymentGateway::class, $this->gateway);
    }

    public function test_confirmed_bookings_accept_and_reject_reschedule_without_mutating_flight_or_finances(): void
    {
        $leg = $this->published();
        $clientA = $this->client();
        $clientB = $this->client();
        $bookingA = $this->confirmedBooking($leg, $clientA, '8a3-reschedule-a');
        $bookingB = $this->confirmedBooking($leg, $clientB, '8a3-reschedule-b');
        $this->assertSame(EmptyLegBookingStatus::Confirmed, $bookingA->status, 'first booking payment confirmation failed');
        $this->assertSame(EmptyLegBookingStatus::Confirmed, $bookingB->status, 'second booking status='.$bookingB->status->value.' financial='.$bookingB->financial_status->value.' paid='.$bookingB->paid_minor.' attempts='.json_encode($bookingB->paymentAttempts()->get(['status', 'failure_code'])));
        $original = [
            'departure_at' => $leg->fresh()->departure_at->toISOString(),
            'arrival_at' => $leg->fresh()->arrival_at->toISOString(),
            'aircraft_id' => (int) $leg->aircraft_id,
            'price_per_seat_minor' => (int) $leg->publication->price_per_seat_minor,
            'booking_a_paid' => (int) $bookingA->fresh()->paid_minor,
            'booking_a_balance' => (int) $bookingA->fresh()->balance_minor,
            'booking_b_paid' => (int) $bookingB->fresh()->paid_minor,
            'booking_b_balance' => (int) $bookingB->fresh()->balance_minor,
            'payment_count' => EmptyLegPaymentAttempt::query()->whereIn('booking_id', [$bookingA->id, $bookingB->id])->count(),
        ];

        $provider = $leg->provider->user;
        $this->withToken(TokenApi::issue($provider));
        $responseA = $this->createProposal($bookingA);
        $this->assertSame(201, $responseA->status(), $responseA->getContent());
        $proposalA = $responseA->json('proposal');
        $responseB = $this->createProposal($bookingB);
        $this->assertSame(201, $responseB->status(), $responseB->getContent());
        $proposalB = $responseB->json('proposal');
        $this->assertDatabaseHas('empty_leg_event_outbox', ['event_type' => 'empty_legs.reschedule.proposed', 'aggregate_id' => $bookingA->id]);

        $this->withToken(TokenApi::issue($this->client()));
        $this->getJson('/api/v1/client/empty-leg-bookings/'.$bookingA->id.'/reschedule-proposals')->assertNotFound();
        $this->withToken(TokenApi::issue($clientA));
        $this->getJson('/api/v1/client/empty-leg-bookings/'.$bookingA->id.'/reschedule-proposals')
            ->assertOk()->assertJsonPath('proposals.data.0.uuid', $proposalA['uuid']);
        $this->postJson($this->decisionUrl($bookingA, $proposalA, 'accept'))->assertOk()
            ->assertJsonPath('proposal.status', 'accepted')->assertJsonPath('operation_changed', false);
        $this->postJson($this->decisionUrl($bookingA, $proposalA, 'accept'))->assertOk();
        $this->postJson($this->decisionUrl($bookingA, $proposalA, 'reject'))->assertConflict();

        $this->withToken(TokenApi::issue($clientB));
        $this->postJson($this->decisionUrl($bookingB, $proposalB, 'reject'))->assertOk()
            ->assertJsonPath('proposal.status', 'rejected')->assertJsonPath('operation_changed', false);
        $this->postJson($this->decisionUrl($bookingB, $proposalB, 'reject'))->assertOk();

        $this->withToken(TokenApi::issue($this->provider()->user));
        $this->postJson('/api/v1/operator/empty-leg-bookings/'.$bookingA->id.'/reschedule-proposals', [
            'proposed_departure_at' => now('UTC')->addDays(6)->toISOString(),
            'proposed_arrival_at' => now('UTC')->addDays(6)->addHours(2)->toISOString(),
            'reason' => 'Propuesta de prueba de proveedor ajeno',
        ])->assertNotFound();
        $this->withToken(TokenApi::issue(Usuario::factory()->create(['role' => 'admin'])));
        $this->getJson('/api/v1/admin/empty-leg-reschedule-proposals?per_page=100')->assertOk()
            ->assertJsonFragment(['uuid' => $proposalA['uuid'], 'status' => 'accepted'])
            ->assertJsonFragment(['uuid' => $proposalB['uuid'], 'status' => 'rejected']);

        $this->assertSame($original['departure_at'], $leg->fresh()->departure_at->toISOString());
        $this->assertSame($original['arrival_at'], $leg->fresh()->arrival_at->toISOString());
        $this->assertSame($original['aircraft_id'], (int) $leg->fresh()->aircraft_id);
        $this->assertSame($original['price_per_seat_minor'], (int) $leg->publication->fresh()->price_per_seat_minor);
        $this->assertSame(EmptyLegBookingStatus::Confirmed, $bookingA->fresh()->status);
        $this->assertSame(EmptyLegBookingStatus::Confirmed, $bookingB->fresh()->status);
        $this->assertSame($original['booking_a_paid'], (int) $bookingA->fresh()->paid_minor);
        $this->assertSame($original['booking_a_balance'], (int) $bookingA->fresh()->balance_minor);
        $this->assertSame($original['booking_b_paid'], (int) $bookingB->fresh()->paid_minor);
        $this->assertSame($original['booking_b_balance'], (int) $bookingB->fresh()->balance_minor);
        $this->assertSame($original['payment_count'], EmptyLegPaymentAttempt::query()->whereIn('booking_id', [$bookingA->id, $bookingB->id])->count());
        $this->assertDatabaseHas('empty_leg_event_outbox', ['event_type' => 'empty_legs.reschedule.accepted', 'aggregate_id' => $bookingA->id]);
        $this->assertDatabaseHas('empty_leg_event_outbox', ['event_type' => 'empty_legs.reschedule.rejected', 'aggregate_id' => $bookingB->id]);
    }

    public function test_operational_completion_validates_confirmation_ownership_and_preserves_financial_snapshot(): void
    {
        $leg = $this->published();
        $owner = $leg->provider->user;
        $client = $this->client();
        $booking = $this->confirmedBooking($leg, $client, '8a3-completion');
        $completionUrl = '/api/v1/operator/empty-legs/'.$leg->id.'/complete';
        $before = $booking->fresh()->only(['status', 'financial_status', 'paid_minor', 'refunded_minor', 'balance_minor', 'total_minor']);

        $this->withToken(TokenApi::issue($owner));
        $this->postJson($completionUrl, ['service_performed' => true, 'completion_note' => 'Servicio confirmado antes de la salida'])->assertConflict();
        $this->postJson($completionUrl, ['service_performed' => true, 'completion_note' => ''])->assertUnprocessable();
        $this->postJson($completionUrl, ['service_performed' => false, 'completion_note' => 'Nota de prueba suficientemente larga'])->assertUnprocessable();
        $this->withToken(TokenApi::issue($this->provider()->user));
        $this->postJson($completionUrl, ['service_performed' => true, 'completion_note' => 'Proveedor diferente intenta cerrar'])->assertNotFound();
        $this->withToken(TokenApi::issue($client));
        $this->postJson($completionUrl, ['service_performed' => true, 'completion_note' => 'Cliente no autorizado intenta cerrar'])->assertForbidden();

        $historicalSource = $this->published();
        $historical = $this->historicalLegWithConfirmedBooking($historicalSource, $client);
        $historicalUrl = '/api/v1/operator/empty-legs/'.$historical->id.'/complete';
        $this->withToken(TokenApi::issue($historical->provider->user));
        $this->postJson($historicalUrl, ['service_performed' => true, 'completion_note' => 'El servicio Empty Leg fue realizado correctamente.'])
            ->assertOk()->assertJsonPath('financial_obligations_changed', false);
        $this->postJson($historicalUrl, ['service_performed' => true, 'completion_note' => 'Segundo envío idempotente de cierre.'])
            ->assertOk()->assertJsonPath('completion.completion_note', 'El servicio Empty Leg fue realizado correctamente.');
        $this->assertSame(1, DB::table('empty_leg_operational_completions')->where('empty_leg_id', $historical->id)->count());
        $this->assertDatabaseHas('empty_leg_event_outbox', ['event_type' => 'empty_legs.flight.completed', 'aggregate_id' => $historical->publication->bookings()->first()->id]);

        $this->withToken(TokenApi::issue(Usuario::factory()->create(['role' => 'admin'])));
        $this->getJson('/api/v1/admin/empty-leg-completions')->assertOk()->assertJsonPath('completions.total', 1);
        $this->assertSame($before['status']->value, $booking->fresh()->status->value);
        $this->assertSame($before['financial_status']->value, $booking->fresh()->financial_status->value);
        $this->assertSame((int) $before['paid_minor'], (int) $booking->fresh()->paid_minor);
        $this->assertSame((int) $before['refunded_minor'], (int) $booking->fresh()->refunded_minor);
        $this->assertSame((int) $before['balance_minor'], (int) $booking->fresh()->balance_minor);
        $this->assertSame((int) $before['total_minor'], (int) $booking->fresh()->total_minor);
    }

    private function confirmedBooking(EmptyLeg $leg, Usuario $client, string $key): EmptyLegBooking
    {
        config(['empty_legs.balance_due_days' => 30]);
        $this->withToken(TokenApi::issue($client));
        $bookingId = $this->postJson('/api/v1/client/empty-legs/'.$leg->id.'/bookings', ['quantity' => 1], ['Idempotency-Key' => $key])
            ->assertCreated()->json('booking.id');
        $booking = EmptyLegBooking::query()->findOrFail($bookingId);
        $this->putJson('/api/v1/client/empty-leg-bookings/'.$bookingId.'/passengers', ['passengers' => [['full_name' => 'Synthetic E2E Passenger']]])->assertOk();
        $this->acceptSyntheticTerms($booking);
        $paymentId = $this->postJson('/api/v1/client/empty-leg-bookings/'.$bookingId.'/payment-intents', ['purpose' => 'deposit'], ['Idempotency-Key' => $key.'-deposit'])
            ->assertCreated()->json('payment.id');
        $attempt = EmptyLegPaymentAttempt::query()->where('uuid', $paymentId)->firstOrFail();
        $intent = $this->gateway->retrievePaymentIntent((string) $attempt->stripe_payment_intent_id);
        $intent->status = 'succeeded';
        $intent->amount_received = (int) $attempt->amount_requested_minor;
        app(EmptyLegPaymentWebhookService::class)->applyIntent($intent, 'payment_intent.succeeded', 'evt-'.$key, now('UTC')->timestamp, 'webhook');

        return $booking->fresh();
    }

    private function createProposal(EmptyLegBooking $booking)
    {
        return $this->postJson('/api/v1/operator/empty-leg-bookings/'.$booking->id.'/reschedule-proposals', [
            'proposed_departure_at' => now('UTC')->addDays(8)->toISOString(),
            'proposed_arrival_at' => now('UTC')->addDays(8)->addHours(2)->toISOString(),
            'reason' => 'Ajuste operacional solicitado para validar la propuesta.',
        ]);
    }

    private function decisionUrl(EmptyLegBooking $booking, array $proposal, string $decision): string
    {
        return '/api/v1/client/empty-leg-bookings/'.$booking->id.'/reschedule-proposals/'.$proposal['uuid'].'/'.$decision;
    }

    private function published(): EmptyLeg
    {
        $leg = $this->leg();

        return app(EmptyLegService::class)->transition($leg->provider_id, $leg->id, EmptyLegPublicationStatus::Published, 'Synthetic operational E2E fixture');
    }

    private function historicalLegWithConfirmedBooking(EmptyLeg $source, Usuario $client): EmptyLeg
    {
        $departure = CarbonImmutable::now('UTC')->subDays(2)->startOfMinute();
        $arrival = $departure->addHours(2);
        DB::table('empty_legs')->where('id', $source->id)->update(['departure_at' => $departure, 'arrival_at' => $arrival, 'updated_at' => now('UTC')]);
        $block = AircraftAvailabilityBlock::query()->where('empty_leg_id', $source->id)->first();
        $zone = $source->originAirport->timezone ?: 'UTC';
        if ($block) {
            $block->start_datetime = $departure->setTimezone($zone);
            $block->end_datetime = $arrival->setTimezone($zone);
            $block->save();
        }

        $now = now('UTC');
        DB::table('empty_leg_bookings')->insert([
            'folio' => (string) Str::uuid(), 'publication_id' => $source->publication->id, 'client_id' => $client->id,
            'quantity' => 1, 'status' => 'confirmed', 'unit_price_minor' => 245000, 'currency' => 'MXN',
            'total_minor' => 245000, 'deposit_percent' => 50, 'deposit_minor' => 122500, 'balance_minor' => 122500,
            'expires_at' => $now->copy()->subDay(), 'paid_minor' => 122500, 'refunded_minor' => 0,
            'financial_status' => EmptyLegFinancialStatus::PartiallyPaid->value, 'balance_due_at' => $now->copy()->addDays(30),
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $attributes = [
            'aircraft_id' => $source->aircraft_id, 'block_type' => 'empty_leg', 'source' => 'empty_leg_inventory',
            'start_datetime' => $departure->setTimezone($zone), 'end_datetime' => $arrival->setTimezone($zone),
            'status' => 'booked', 'hold_expires_at' => null, 'released_at' => null,
        ];
        if ($block) {
            $block->refresh();
            $block->update($attributes);
        } else {
            $source->protection()->create($attributes);
        }

        return $source->fresh(['publication.bookings', 'aircraft', 'originAirport']);
    }
}
