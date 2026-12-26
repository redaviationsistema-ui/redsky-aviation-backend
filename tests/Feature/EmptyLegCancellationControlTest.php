<?php

namespace Tests\Feature;

use App\Enumeraciones\EmptyLegPublicationStatus;
use App\Modelos\EmptyLegBooking;
use App\Modelos\EmptyLegContract;
use App\Modelos\EmptyLegContractEvent;
use App\Modelos\EmptyLegPaymentAttempt;
use App\Modelos\EmptyLegRefundPolicy;
use App\Modelos\EmptyLegTestAccount;
use App\Modelos\EmptyLegTestProvider;
use App\Modelos\TokenApi;
use App\Modelos\Usuario;
use App\Servicios\EmptyLegs\EmptyLegPaymentGateway;
use App\Servicios\EmptyLegs\EmptyLegPaymentWebhookService;
use App\Servicios\EmptyLegs\EmptyLegCancellationService;
use App\Servicios\EmptyLegs\EmptyLegRefundPolicyRegistry;
use App\Servicios\EmptyLegs\EmptyLegService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EmptyLegBookingFixtures;
use Tests\Support\FakeEmptyLegPaymentGateway;
use Tests\Support\FinancialPermissionTestSupport;
use Tests\TestCase;

class EmptyLegCancellationControlTest extends TestCase
{
    use DatabaseTransactions;
    use EmptyLegBookingFixtures;
    use FinancialPermissionTestSupport;

    private FakeEmptyLegPaymentGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql') $this->markTestSkipped('PostgreSQL required.');
        config(['app.env' => 'testing', 'empty_legs.bookings_enabled' => true, 'empty_legs.payments_enabled' => true,
            'empty_legs.test_payments_enabled' => true, 'empty_legs.live_payments_enabled' => false, 'empty_legs.balance_due_days' => 30,
            'services.stripe.secret' => 'sk_live_cancelfakeonly', 'services.stripe.publishable' => 'pk_live_cancelfakeonly',
            'services.stripe.webhook_secret' => 'whsec_live_cancelfakeonly', 'services.stripe.test_secret' => 'sk_test_cancelfixture',
            'services.stripe.webhook_secret_mode' => 'live', 'services.stripe.test_webhook_secret_mode' => 'test',
            'services.stripe.test_publishable' => 'pk_test_cancelfixture', 'services.stripe.test_webhook_secret' => 'whsec_test_cancelfixture']);
        $this->gateway = new FakeEmptyLegPaymentGateway;
        $this->app->instance(EmptyLegPaymentGateway::class, $this->gateway);
    }

    public function test_rejection_request_waits_for_policy_and_is_idempotent_without_creating_refund(): void
    {
        [$booking, $client] = $this->rejectedPaidBooking();
        $token = TokenApi::issue($client);
        $path = '/api/v1/client/empty-leg-bookings/'.$booking->id.'/cancellation-requests';
        $headers = ['Authorization' => 'Bearer '.$token, 'Idempotency-Key' => 'cancel-request-a1-001'];
        $first = $this->postJson($path, ['reason' => 'Solicito cancelar después de rechazar el contrato'], $headers);
        $this->assertSame(201, $first->status(), $first->getContent());
        $first
            ->assertCreated()->assertJsonPath('cancellation.status', 'pending_policy')
            ->assertJsonPath('cancellation.proposed_refund_minor', null)
            ->assertJsonPath('cancellation.financial_scope', 'test');
        $this->postJson($path, ['reason' => 'Solicito cancelar después de rechazar el contrato'], $headers)
            ->assertCreated()->assertJsonPath('cancellation.uuid', $first->json('cancellation.uuid'));
        $this->assertDatabaseCount('empty_leg_cancellation_cases', 1);
        $this->assertDatabaseCount('empty_leg_refunds', 0);
        $this->assertSame('confirmed', $booking->fresh()->status->value);
        $this->assertDatabaseCount('empty_leg_refund_policies', 0);
    }

    public function test_legacy_financial_refund_endpoint_cannot_bypass_declined_contract_case(): void
    {
        [$booking, $client, $attempt] = $this->rejectedPaidBooking();
        $admin = Usuario::factory()->create(['role' => 'admin']);
        $this->grantAllEmptyLegPermissions($admin);
        config(['empty_legs.financial_admin_user_ids' => [$admin->id]]);
        $this->withToken(TokenApi::issue($admin))->postJson('/api/v1/admin/empty-leg-payments/'.$attempt->uuid.'/refunds',
            ['amount_minor' => $attempt->amount_received_minor, 'reason' => 'Evitar flujo de aprobación'],
            ['Idempotency-Key' => 'cancel-bypass-a1-001'])->assertConflict();
        $this->assertDatabaseCount('empty_leg_refunds', 0);
        $this->assertSame('confirmed', $booking->fresh()->status->value);
    }

    public function test_approved_test_policy_refund_confirms_before_cancelling_and_releasing_seat(): void
    {
        [$booking, $client] = $this->rejectedPaidBooking();
        $policyCreator = Usuario::factory()->create(['role' => 'admin']);
        $policyApprover = Usuario::factory()->create(['role' => 'admin']);
        $registry = app(EmptyLegRefundPolicyRegistry::class);
        $policy = $registry->createDraft(['version' => 'cancel-test-100-v1', 'refund_percent' => 100], (int) $policyCreator->id);
        $policy = $registry->submit($policy);
        $policy = $registry->approve($policy, (int) $policyApprover->id, 'A1-APPROVAL-REF-100');
        $registry->activate($policy);

        $clientToken = TokenApi::issue($client);
        $this->withToken($clientToken)->postJson('/api/v1/client/empty-leg-bookings/'.$booking->id.'/cancellation-requests',
            ['reason' => 'El cliente rechazó la versión del contrato'], ['Idempotency-Key' => 'cancel-test-refund-a1-001'])
            ->assertCreated()->assertJsonPath('cancellation.status', 'pending_approval')
            ->assertJsonPath('cancellation.proposed_refund_minor', $booking->paid_minor);
        $case = \App\Modelos\EmptyLegCancellationCase::query()->where('booking_id', $booking->id)->firstOrFail();
        $processed = app(EmptyLegCancellationService::class)->authorizeAndProcess((int) $case->id, (int) $policyApprover->id, 'CANCEL-APPROVED-A1');

        $this->assertSame('cancelled', $processed->status);
        $this->assertSame('succeeded', $processed->refund->status->value);
        $this->assertSame('cancelled', $booking->fresh()->status->value);
        $this->assertSame('test', $processed->financial_scope);
        $this->assertCount(1, $this->gateway->refunds);
        $this->assertSame('released', $booking->publication->emptyLeg->protection()->first()->fresh()->status);

        app(EmptyLegPaymentWebhookService::class)->applyRefund((object) [
            'id' => $processed->refund->stripe_refund_id,
            'status' => 'succeeded',
            'amount' => $processed->refund->amount_minor,
            'currency' => strtolower($processed->refund->currency),
            'payment_intent' => $processed->attempt->stripe_payment_intent_id,
            'metadata' => (object) ['empty_leg_refund_id' => $processed->refund->uuid],
            'livemode' => false,
        ], 'evt_cancel_duplicate_'.Str::uuid(), 'refund.updated', 'webhook', null, false);
        $this->assertDatabaseCount('empty_leg_refunds', 1);
        $this->assertSame('cancelled', $booking->fresh()->status->value);
    }

    private function rejectedPaidBooking(): array
    {
        $provider = $this->provider();
        $testAdmin = Usuario::factory()->create(['role' => 'admin']);
        EmptyLegTestProvider::query()->create(['provider_id' => $provider->id, 'authorized_by' => $testAdmin->id, 'active' => true, 'reason' => 'A1 cancellation fixture']);
        $leg = $this->testLegForProvider((int) $provider->id);
        $published = app(EmptyLegService::class)->transition($leg->provider_id, $leg->id, EmptyLegPublicationStatus::Published, null);
        $client = $this->client();
        $testAdmin = Usuario::factory()->create(['role' => 'admin']);
        EmptyLegTestAccount::query()->create(['user_id' => $client->id, 'authorized_by' => $testAdmin->id, 'active' => true, 'reason' => 'A1 cancellation fixture']);
        $token = TokenApi::issue($client);
        $bookingId = $this->withToken($token)->postJson('/api/v1/client/empty-legs/'.$published->id.'/bookings', ['quantity' => 1],
            ['Idempotency-Key' => 'cancel-fixture-hold-'.Str::uuid()])->assertCreated()->json('booking.id');
        $booking = EmptyLegBooking::query()->findOrFail($bookingId);
        $this->withToken($token)->putJson('/api/v1/client/empty-leg-bookings/'.$bookingId.'/passengers',
            ['passengers' => [['full_name' => 'Cancellation Test']]])->assertOk();
        $this->acceptSyntheticTerms($booking);
        $paymentResponse = $this->withToken($token)->postJson('/api/v1/client/empty-leg-bookings/'.$bookingId.'/payment-intents', ['purpose' => 'deposit'],
            ['Idempotency-Key' => 'cancel-fixture-payment-'.Str::uuid()]);
        $this->assertSame(201, $paymentResponse->status(), $paymentResponse->getContent());
        $attempt = EmptyLegPaymentAttempt::query()->where('booking_id', $bookingId)->firstOrFail();
        $intent = $this->gateway->retrievePaymentIntent((string) $attempt->stripe_payment_intent_id, 'test');
        $intent->status = 'succeeded';
        $intent->amount_received = (int) $attempt->amount_requested_minor;
        app(EmptyLegPaymentWebhookService::class)->applyIntent($intent, 'payment_intent.succeeded', 'evt_cancel_'.Str::uuid(), now('UTC')->timestamp, 'test');
        $booking->refresh();
        $contract = EmptyLegContract::query()->create(['empty_leg_booking_id' => $booking->id, 'contract_uuid' => (string) Str::uuid(),
            'status' => 'declined', 'template_version' => 'fixture', 'current_document_version' => 1,
            'snapshot' => ['synthetic_fixture' => true], 'generated_at' => now('UTC')]);
        EmptyLegContractEvent::query()->create(['contract_id' => $contract->id, 'empty_leg_booking_id' => $booking->id,
            'actor_user_id' => $client->id, 'event' => 'signature_declined', 'from_status' => 'sent', 'to_status' => 'declined',
            'reason_code' => 'client_rejected_fixture', 'metadata' => ['synthetic_fixture' => true], 'created_at' => now('UTC')]);

        return [$booking->fresh(), $client, $attempt->fresh()];
    }

    private function testLegForProvider(int $providerId): \App\Modelos\EmptyLeg
    {
        $origin = \App\Modelos\Aeropuerto::query()->create(['icao' => strtoupper(Str::random(4)), 'name' => 'A1 TEST origin', 'latitude' => 19.43, 'longitude' => -99.07, 'status' => 'active']);
        $destination = \App\Modelos\Aeropuerto::query()->create(['icao' => strtoupper(Str::random(4)), 'name' => 'A1 TEST destination', 'latitude' => 20.53, 'longitude' => -103.31, 'status' => 'active']);
        $aircraft = \App\Modelos\Aeronave::factory()->create([
            'provider_id' => $providerId, 'is_empty_leg_test' => true, 'capacity' => 6, 'range_km' => 4000,
            'registration' => 'XA-'.Str::upper(Str::random(8)), 'base_airport_id' => $origin->id,
            'base_airport' => $origin->icao, 'approved_at' => now(), 'status' => 'active',
        ]);

        return app(EmptyLegService::class)->save($providerId, null, [
            'aircraft_id' => $aircraft->id, 'origin_airport_id' => $origin->id, 'destination_airport_id' => $destination->id,
            'departure_at' => now('UTC')->addDay()->toISOString(), 'arrival_at' => now('UTC')->addDay()->addHours(2)->toISOString(),
            'booking_deadline_at' => now('UTC')->addHours(20)->toISOString(), 'offered_seats' => 2,
            'price_per_seat_minor' => 20000, 'currency' => 'MXN', 'deposit_percent' => 50,
        ]);
    }
}
