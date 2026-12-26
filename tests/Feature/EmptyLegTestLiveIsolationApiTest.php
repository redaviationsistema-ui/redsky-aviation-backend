<?php

namespace Tests\Feature;

use App\Enumeraciones\EmptyLegPublicationStatus;
use App\Modelos\EmptyLegTestAccount;
use App\Modelos\EmptyLegTestProvider;
use App\Modelos\EmptyLegPaymentAttempt;
use App\Modelos\EmptyLegContract;
use App\Modelos\EmptyLegContractDocument;
use App\Modelos\EmptyLegOutboxEvent;
use App\Modelos\EmptyLegNotificationDelivery;
use App\Modelos\Notificacion;
use App\Modelos\TokenApi;
use App\Modelos\Usuario;
use App\Servicios\EmptyLegs\EmptyLegNotificationDispatcher;
use App\Servicios\EmptyLegs\EmptyLegNotificationPresenter;
use App\Servicios\EmptyLegs\EmptyLegPaymentGateway;
use App\Servicios\EmptyLegs\EmptyLegPaymentWebhookService;
use App\Servicios\EmptyLegs\EmptyLegService;
use App\Servicios\EmptyLegs\EmptyLegContractService;
use App\Servicios\EmptyLegs\EmptyLegDocuSignProfileResolver;
use App\Servicios\Pagos\FinancialEnvironmentIdentityResolver;
use App\Servicios\Notificaciones\FirebaseCloudMessagingGateway;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\EmptyLegBookingFixtures;
use Tests\Support\FakeEmptyLegPaymentGateway;
use Tests\Support\FinancialPermissionTestSupport;
use Tests\TestCase;

/** Uses the prepared A1 schema and never invokes Laravel migrations. */
class EmptyLegTestLiveIsolationApiTest extends TestCase
{
    use DatabaseTransactions;
    use EmptyLegBookingFixtures;
    use FinancialPermissionTestSupport;

    private FakeEmptyLegPaymentGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        if (! Schema::hasTable('empty_leg_test_accounts') || ! Schema::hasTable('empty_leg_test_providers')) {
            $this->markTestSkipped('The reviewed TEST isolation migration is not present in prepared A1.');
        }
        config(['empty_legs.bookings_enabled' => true, 'empty_legs.test_payments_enabled' => true,
            'empty_legs.payments_enabled' => true, 'empty_legs.live_payments_enabled' => true,
            'empty_legs.balance_due_days' => 30,
            'services.stripe.secret' => 'sk_live_isolationfakeonly',
            'services.stripe.publishable' => 'pk_live_isolationfakeonly',
            'services.stripe.webhook_secret' => 'whsec_live_isolation_fake_only',
            'services.stripe.webhook_secret_mode' => 'live',
            'services.stripe.test_secret' => 'sk_test_isolationfakeonly',
            'services.stripe.test_publishable' => 'pk_test_isolationfakeonly',
            'services.stripe.test_webhook_secret' => 'whsec_test_isolation_fake_only',
            'services.stripe.test_webhook_secret_mode' => 'test']);
        $this->gateway = new FakeEmptyLegPaymentGateway;
        $this->app->instance(EmptyLegPaymentGateway::class, $this->gateway);
    }

    private function publishedLive(): \App\Modelos\EmptyLeg
    {
        $leg = $this->leg();
        return app(EmptyLegService::class)->transition($leg->provider_id, (int) $leg->id, EmptyLegPublicationStatus::Published, null);
    }

    private function publishedTest(): \App\Modelos\EmptyLeg
    {
        $provider = $this->provider();
        $admin = Usuario::factory()->create(['role' => 'admin']);
        EmptyLegTestProvider::query()->create(['provider_id' => $provider->id, 'authorized_by' => $admin->id, 'active' => true, 'reason' => 'A1 synthetic fixture']);
        $leg = $this->legForProvider($provider->id, true);
        return app(EmptyLegService::class)->transition($provider->id, (int) $leg->id, EmptyLegPublicationStatus::Published, null);
    }

    private function publishedDemo(): \App\Modelos\EmptyLeg
    {
        $identity = $this->createMock(FinancialEnvironmentIdentityResolver::class);
        $identity->method('demoIdentity')->willReturn(['verified' => true, 'reasons' => []]);
        $this->app->instance(FinancialEnvironmentIdentityResolver::class, $identity);
        config(['financial_environment.environment' => 'demo']);
        $provider = $this->provider();
        $admin = Usuario::factory()->create(['role' => Usuario::ROLE_ADMIN, 'status' => 'active']);
        EmptyLegTestProvider::query()->create([
            'provider_id' => $provider->id, 'authorized_by' => $admin->id,
            'active' => true, 'reason' => 'Explicit provider TEST authorization for A1 fixture',
        ]);
        $leg = $this->legForProvider($provider->id, true);
        return app(EmptyLegService::class)->transition($provider->id, (int) $leg->id, EmptyLegPublicationStatus::Published, null);
    }

    private function legForProvider(int $providerId, bool $test): \App\Modelos\EmptyLeg
    {
        $provider = \App\Modelos\Proveedor::query()->findOrFail($providerId);
        $origin = \App\Modelos\Aeropuerto::query()->create(['icao' => strtoupper(Str::random(4)), 'name' => 'TEST origin', 'latitude' => 19.43, 'longitude' => -99.07, 'status' => 'active']);
        $destination = \App\Modelos\Aeropuerto::query()->create(['icao' => strtoupper(Str::random(4)), 'name' => 'TEST destination', 'latitude' => 20.53, 'longitude' => -103.31, 'status' => 'active']);
        $aircraft = \App\Modelos\Aeronave::factory()->create([
            'provider_id' => $providerId, 'is_empty_leg_test' => $test, 'capacity' => 6, 'range_km' => 4000,
            'registration' => 'XA-'.Str::upper(Str::random(8)), 'base_airport_id' => $origin->id,
            'base_airport' => $origin->icao, 'approved_at' => now(), 'status' => 'active',
        ]);
        return app(EmptyLegService::class)->save($providerId, null, [
            'aircraft_id' => $aircraft->id, 'origin_airport_id' => $origin->id, 'destination_airport_id' => $destination->id,
            'departure_at' => now('UTC')->addDay()->toISOString(), 'arrival_at' => now('UTC')->addDay()->addHours(2)->toISOString(),
            'booking_deadline_at' => now('UTC')->addHours(20)->toISOString(), 'offered_seats' => 3,
            'price_per_seat_minor' => 245000, 'currency' => 'MXN', 'deposit_percent' => 50,
        ]);
    }

    private function authorizeClient(Usuario $user, bool $active = true): void
    {
        $admin = Usuario::factory()->create(['role' => 'admin']);
        EmptyLegTestAccount::query()->create(['user_id' => $user->id, 'authorized_by' => $admin->id, 'active' => $active, 'reason' => 'A1 synthetic fixture']);
    }

    public function test_live_catalog_and_direct_id_never_expose_test_publications(): void
    {
        $live = $this->publishedLive();
        $test = $this->publishedTest();
        $client = $this->client();
        $this->withToken(TokenApi::issue($client));

        $this->getJson('/api/v1/client/empty-legs')->assertOk()->assertJsonFragment(['id' => $live->id])->assertJsonMissing(['id' => $test->id]);
        $this->getJson('/api/v1/client/empty-legs/'.$test->id)->assertNotFound();
        $this->getJson('/api/v1/admin/empty-legs')->assertForbidden();
    }

    public function test_active_test_client_gets_only_test_catalog_and_revocation_does_not_fall_through_to_live(): void
    {
        $live = $this->publishedLive();
        $test = $this->publishedTest();
        $client = $this->client();
        $this->authorizeClient($client);
        $token = TokenApi::issue($client);
        $this->withToken($token);
        $this->getJson('/api/v1/client/empty-legs')->assertOk()->assertJsonFragment(['id' => $test->id])->assertJsonMissing(['id' => $live->id]);
        $this->getJson('/api/v1/client/empty-legs/'.$live->id)->assertNotFound();
        EmptyLegTestAccount::query()->where('user_id', $client->id)->update(['active' => false]);
        $this->getJson('/api/v1/client/empty-legs/'.$test->id)->assertNotFound();
        $this->getJson('/api/v1/client/empty-legs/'.$live->id)->assertNotFound();
    }

    public function test_verified_demo_client_can_book_and_pay_test_without_account_authorization_but_provider_requires_explicit_test_grant(): void
    {
        $leg = $this->publishedDemo();
        self::assertSame('demo-synthetic-v1', app(EmptyLegContractService::class)->approvedTemplateVersion());
        $client = $this->client();
        $client->forceFill(['status' => 'active'])->save();
        $this->assertDatabaseMissing('empty_leg_test_accounts', ['user_id' => $client->id]);
        $this->assertDatabaseHas('empty_leg_test_providers', ['provider_id' => $leg->provider_id, 'active' => true]);

        $this->withToken(TokenApi::issue($client));
        $this->getJson('/api/v1/client/empty-legs/'.$leg->id)->assertOk();
        $bookingResponse = $this->postJson('/api/v1/client/empty-legs/'.$leg->id.'/bookings', ['quantity' => 1],
            ['Idempotency-Key' => 'demo-autonomous-hold-'.Str::uuid()])->assertCreated();
        $bookingId = (int) $bookingResponse->json('booking.id');
        $this->assertDatabaseHas('empty_leg_bookings', ['id' => $bookingId, 'is_test' => true]);
        $this->putJson('/api/v1/client/empty-leg-bookings/'.$bookingId.'/passengers',
            ['passengers' => [['full_name' => 'Synthetic DEMO Passenger']]])->assertOk();
        $this->getJson('/api/v1/client/empty-leg-bookings/'.$bookingId.'/payment-availability')
            ->assertOk()->assertJsonPath('availability.payment_mode', 'test')
            ->assertJsonPath('availability.payments_available', true)
            ->assertJsonPath('availability.actions.deposit.allowed', true)
            ->assertJsonPath('availability.stripe_publishable_key', 'pk_test_isolationfakeonly');
        $this->postJson('/api/v1/client/empty-leg-bookings/'.$bookingId.'/payment-intents', ['purpose' => 'deposit'],
            ['Idempotency-Key' => 'demo-autonomous-payment-'.Str::uuid()])
            ->assertCreated()->assertJsonPath('payment.payment_mode', 'test');
    }

    public function test_test_hold_is_marked_test_and_cannot_be_opened_or_mutated_after_revocation(): void
    {
        $test = $this->publishedTest();
        $client = $this->client();
        $this->authorizeClient($client);
        $this->withToken(TokenApi::issue($client));
        $response = $this->postJson('/api/v1/client/empty-legs/'.$test->id.'/bookings', ['quantity' => 1], ['Idempotency-Key' => 'a1-test-scope-'.Str::uuid()])->assertCreated();
        $bookingId = (int) $response->json('booking.id');
        $this->assertDatabaseHas('empty_leg_bookings', ['id' => $bookingId, 'is_test' => true]);

        $outbox = EmptyLegOutboxEvent::query()->where('aggregate_type', 'booking')->where('aggregate_id', $bookingId)->firstOrFail();
        $presenter = $this->createMock(EmptyLegNotificationPresenter::class);
        $presenter->expects($this->never())->method('present');
        $firebase = $this->createMock(FirebaseCloudMessagingGateway::class);
        $firebase->expects($this->never())->method('send');
        self::assertSame('test_suppressed', (new EmptyLegNotificationDispatcher($presenter, $firebase))->dispatch($outbox));
        $this->assertDatabaseMissing('empty_leg_notification_deliveries', ['event_uuid' => $outbox->event_uuid]);
        $this->assertDatabaseMissing('notifications', ['type' => $outbox->event_type, 'user_id' => $client->id]);

        $this->putJson('/api/v1/client/empty-leg-bookings/'.$bookingId.'/passengers',
            ['passengers' => [['full_name' => 'Synthetic Passenger']]])->assertOk();

        $this->getJson('/api/v1/client/empty-leg-bookings/'.$bookingId.'/payment-availability')
            ->assertOk()->assertJsonPath('availability.payments_available', true)
            ->assertJsonPath('availability.payment_mode', 'test')
            ->assertJsonPath('availability.stripe_publishable_key', 'pk_test_isolationfakeonly');
        $created = $this->postJson('/api/v1/client/empty-leg-bookings/'.$bookingId.'/payment-intents', ['purpose' => 'deposit'], ['Idempotency-Key' => 'test-payment-'.Str::uuid()])
            ->assertCreated()->assertJsonPath('payment.payment_mode', 'test');
        $attempt = \App\Modelos\EmptyLegPaymentAttempt::query()->where('uuid', $created->json('payment.id'))->firstOrFail();
        $this->assertDatabaseHas('empty_leg_payment_attempts', ['id' => $attempt->id, 'stripe_mode' => 'test',
            'financial_scope' => 'test', 'livemode' => false]);
        $this->getJson('/api/v1/client/empty-leg-bookings/'.$bookingId.'/contract')->assertOk()
            ->assertJsonPath('contract_state.actions.generate', false)->assertJsonFragment(['test_booking_contracts_disabled']);
        $this->postJson('/api/v1/client/empty-leg-bookings/'.$bookingId.'/contract/generate', [], ['Idempotency-Key' => 'test-no-contract-'.Str::uuid()])->assertStatus(409);
        $this->assertDatabaseMissing('empty_leg_contracts', ['empty_leg_booking_id' => $bookingId]);

        EmptyLegTestAccount::query()->where('user_id', $client->id)->update(['active' => false]);
        $this->getJson('/api/v1/client/empty-leg-bookings/'.$bookingId)->assertNotFound();
        $this->getJson('/api/v1/client/empty-leg-bookings/'.$bookingId.'/contract')->assertNotFound();
        $this->postJson('/api/v1/client/empty-leg-bookings/'.$bookingId.'/cancel', ['reason' => 'Test'])->assertNotFound();
        $this->assertDatabaseHas('empty_leg_bookings', ['id' => $bookingId, 'is_test' => true, 'status' => 'held']);
    }

    public function test_live_client_and_test_client_cannot_create_cross_scope_bookings(): void
    {
        $live = $this->publishedLive();
        $test = $this->publishedTest();
        $liveClient = $this->client();
        $this->withToken(TokenApi::issue($liveClient));
        $this->postJson('/api/v1/client/empty-legs/'.$test->id.'/bookings', ['quantity' => 1], ['Idempotency-Key' => 'a1-live-cross-'.Str::uuid()])->assertNotFound();

        $testClient = $this->client();
        $this->authorizeClient($testClient);
        $this->withToken(TokenApi::issue($testClient));
        $this->postJson('/api/v1/client/empty-legs/'.$live->id.'/bookings', ['quantity' => 1], ['Idempotency-Key' => 'a1-test-cross-'.Str::uuid()])->assertNotFound();
        $before = app(\App\Servicios\EmptyLegs\EmptyLegInventory::class)->snapshot($live->publication, now('UTC')->toImmutable());
        $this->postJson('/api/v1/client/empty-legs/'.$test->id.'/bookings', ['quantity' => 1], ['Idempotency-Key' => 'a1-test-own-'.Str::uuid()])->assertCreated();
        $after = app(\App\Servicios\EmptyLegs\EmptyLegInventory::class)->snapshot($live->publication, now('UTC')->toImmutable());
        self::assertSame($before['available_seats'], $after['available_seats']);
    }

    public function test_test_gate_and_revoked_authorization_block_attempts_and_secret_reuse(): void
    {
        $leg = $this->publishedTest();
        $client = $this->client();
        $this->authorizeClient($client);
        $this->withToken(TokenApi::issue($client));
        $bookingId = (int) $this->postJson('/api/v1/client/empty-legs/'.$leg->id.'/bookings', ['quantity' => 1],
            ['Idempotency-Key' => 'd1-test-held-'.Str::uuid()])->assertCreated()->json('booking.id');
        $url = '/api/v1/client/empty-leg-bookings/'.$bookingId;
        $this->putJson($url.'/passengers', ['passengers' => [['full_name' => 'Synthetic Passenger']]])->assertOk();

        config(['empty_legs.test_payments_enabled' => false]);
        $key = 'd1-test-payment-disabled';
        $this->postJson($url.'/payment-intents', ['purpose' => 'deposit'], ['Idempotency-Key' => $key])
            ->assertServiceUnavailable()->assertJsonMissingPath('client_secret');
        $this->assertSame(0, EmptyLegPaymentAttempt::query()->where('booking_id', $bookingId)->count());
        $this->assertSame([], $this->gateway->createdParameters);

        config(['empty_legs.test_payments_enabled' => true]);
        $created = $this->postJson($url.'/payment-intents', ['purpose' => 'deposit'], ['Idempotency-Key' => $key])
            ->assertCreated();
        $this->assertNotNull($created->json('client_secret'));
        $this->assertSame(1, count($this->gateway->createdParameters));

        EmptyLegTestAccount::query()->where('user_id', $client->id)->update(['active' => false]);
        $this->postJson($url.'/payment-intents', ['purpose' => 'deposit'], ['Idempotency-Key' => $key])
            ->assertNotFound()->assertJsonMissingPath('client_secret');
        $this->postJson($url.'/payments/'.$created->json('payment.id').'/recover')
            ->assertNotFound()->assertJsonMissingPath('client_secret');
        $this->assertSame(1, count($this->gateway->createdParameters));
    }

    public function test_authorized_test_booking_passenger_update_and_cancel_remain_in_test_scope(): void
    {
        $test = $this->publishedTest();
        $client = $this->client();
        $this->authorizeClient($client);
        $this->withToken(TokenApi::issue($client));
        $bookingId = (int) $this->postJson('/api/v1/client/empty-legs/'.$test->id.'/bookings', ['quantity' => 1], ['Idempotency-Key' => 'a1-test-life-'.Str::uuid()])
            ->assertCreated()->json('booking.id');
        $path = '/api/v1/client/empty-leg-bookings/'.$bookingId;
        $this->putJson($path.'/passengers', ['passengers' => [['full_name' => 'Synthetic Passenger']]])
            ->assertOk()->assertJsonPath('booking.passengers.0.full_name', 'Synthetic Passenger');
        $this->postJson($path.'/cancel', ['reason' => 'Synthetic lifecycle test'])->assertOk()->assertJsonPath('booking.status', 'cancelled');
        $this->assertDatabaseHas('empty_leg_bookings', ['id' => $bookingId, 'is_test' => true, 'status' => 'cancelled']);
    }

    public function test_test_deposit_is_confirmed_but_balance_is_blocked_until_contract_signature(): void
    {
        $test = $this->publishedTest();
        $client = $this->client();
        $this->authorizeClient($client);
        $this->withToken(TokenApi::issue($client));
        $bookingId = (int) $this->postJson('/api/v1/client/empty-legs/'.$test->id.'/bookings', ['quantity' => 1],
            ['Idempotency-Key' => 'a1-test-settlement-'.Str::uuid()])->assertCreated()->json('booking.id');
        $path = '/api/v1/client/empty-leg-bookings/'.$bookingId;
        $this->putJson($path.'/passengers', ['passengers' => [['full_name' => 'Synthetic Passenger']]])->assertOk();

        $depositKey = 'test-deposit-'.Str::uuid();
        $deposit = $this->postJson($path.'/payment-intents', ['purpose' => 'deposit'], ['Idempotency-Key' => $depositKey])
            ->assertCreated()->json('payment');
        $this->postJson($path.'/payment-intents', ['purpose' => 'deposit'], ['Idempotency-Key' => $depositKey])
            ->assertCreated()->assertJsonPath('payment.id', $deposit['id']);
        $this->assertSame('test', $deposit['payment_mode']);
        $attempt = EmptyLegPaymentAttempt::query()->where('uuid', $deposit['id'])->firstOrFail();
        $intent = $this->gateway->retrievePaymentIntent((string) $attempt->stripe_payment_intent_id, 'test');
        $intent->status = 'succeeded';
        $intent->amount_received = $intent->amount;
        app(EmptyLegPaymentWebhookService::class)->applyIntent($intent, 'payment_intent.succeeded', 'evt_test_deposit_'.Str::uuid(),
            now('UTC')->timestamp, 'test_webhook', null, false);
        $this->assertDatabaseHas('empty_leg_bookings', ['id' => $bookingId, 'is_test' => true, 'status' => 'confirmed',
            'financial_status' => 'partially_paid']);

        $balanceResponse = $this->postJson($path.'/payment-intents', ['purpose' => 'balance'], ['Idempotency-Key' => 'test-balance-'.Str::uuid()]);
        $balanceResponse->assertConflict()
            ->assertJsonPath('code', 'PAYMENT_NOT_AVAILABLE')
            ->assertJsonPath('message', 'contract_signature_required');
        $this->assertSame(1, EmptyLegPaymentAttempt::query()->where('booking_id', $bookingId)->count());
        $this->assertSame(1, count($this->gateway->createdParameters));
        $this->assertDatabaseHas('empty_leg_bookings', ['id' => $bookingId, 'financial_status' => 'partially_paid']);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('reservations', 0);
    }

    public function test_current_verified_contract_signature_authorizes_test_balance(): void
    {
        $test = $this->publishedTest();
        $client = $this->client();
        $bookingId = $this->createConfirmedDepositBooking($test, $client);
        $this->recordVerifiedContractSignature($bookingId, (int) $client->id);

        $path = '/api/v1/client/empty-leg-bookings/'.$bookingId;
        $availability = $this->getJson($path.'/payment-availability')->assertOk()->json('availability');
        $this->assertArrayHasKey('balance', $availability['actions']);
        $this->assertNotContains('contract_signature_required', $availability['unavailable_reasons']);
        $balance = $this->postJson($path.'/payment-intents', ['purpose' => 'balance'], ['Idempotency-Key' => 'test-balance-signed-'.Str::uuid()])
            ->assertCreated()->json('payment');
        $this->assertSame('test', $balance['payment_mode']);
        $this->assertSame(2, EmptyLegPaymentAttempt::query()->where('booking_id', $bookingId)->count());
        $this->assertSame(2, count($this->gateway->createdParameters));
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('reservations', 0);
    }

    public function test_signature_for_another_booking_does_not_authorize_balance(): void
    {
        $test = $this->publishedTest();
        $client = $this->client();
        $firstBookingId = $this->createConfirmedDepositBooking($test, $client);
        $secondBookingId = $this->createConfirmedDepositBooking($test, $client);
        $this->recordVerifiedContractSignature($firstBookingId, (int) $client->id);

        $response = $this->postJson('/api/v1/client/empty-leg-bookings/'.$secondBookingId.'/payment-intents',
            ['purpose' => 'balance'], ['Idempotency-Key' => 'test-balance-other-booking-'.Str::uuid()]);
        $response->assertConflict()->assertJsonPath('code', 'PAYMENT_NOT_AVAILABLE')
            ->assertJsonPath('message', 'contract_signature_required');
        $this->assertSame(1, EmptyLegPaymentAttempt::query()->where('booking_id', $secondBookingId)->count());
    }

    public function test_signature_for_an_older_document_version_does_not_authorize_balance(): void
    {
        $test = $this->publishedTest();
        $client = $this->client();
        $bookingId = $this->createConfirmedDepositBooking($test, $client);
        $this->recordVerifiedContractSignature($bookingId, (int) $client->id, currentVersion: 2, signedVersion: 1);

        $response = $this->postJson('/api/v1/client/empty-leg-bookings/'.$bookingId.'/payment-intents',
            ['purpose' => 'balance'], ['Idempotency-Key' => 'test-balance-old-version-'.Str::uuid()]);
        $response->assertConflict()->assertJsonPath('code', 'PAYMENT_NOT_AVAILABLE')
            ->assertJsonPath('message', 'contract_signature_required');
        $this->assertSame(1, EmptyLegPaymentAttempt::query()->where('booking_id', $bookingId)->count());
    }

    private function createConfirmedDepositBooking(\App\Modelos\EmptyLeg $test, Usuario $client): int
    {
        if (! EmptyLegTestAccount::query()->where('user_id', $client->id)->exists()) {
            $this->authorizeClient($client);
        }
        $this->withToken(TokenApi::issue($client));
        $bookingId = (int) $this->postJson('/api/v1/client/empty-legs/'.$test->id.'/bookings', ['quantity' => 1],
            ['Idempotency-Key' => 'a1-contract-deposit-'.Str::uuid()])->assertCreated()->json('booking.id');
        $path = '/api/v1/client/empty-leg-bookings/'.$bookingId;
        $this->putJson($path.'/passengers', ['passengers' => [['full_name' => 'Synthetic Passenger']]])->assertOk();
        $created = $this->postJson($path.'/payment-intents', ['purpose' => 'deposit'],
            ['Idempotency-Key' => 'a1-contract-deposit-intent-'.Str::uuid()])->assertCreated();
        $attempt = EmptyLegPaymentAttempt::query()->where('uuid', $created->json('payment.id'))->firstOrFail();
        $intent = $this->gateway->retrievePaymentIntent((string) $attempt->stripe_payment_intent_id, 'test');
        $intent->status = 'succeeded';
        $intent->amount_received = $intent->amount;
        app(EmptyLegPaymentWebhookService::class)->applyIntent($intent, 'payment_intent.succeeded', 'evt_a1_contract_deposit_'.Str::uuid(),
            now('UTC')->timestamp, 'test_webhook', null, false);

        return $bookingId;
    }

    private function recordVerifiedContractSignature(int $bookingId, int $clientId, int $currentVersion = 1, int $signedVersion = 1): void
    {
        Storage::fake('charter_private');
        $signedAt = now('UTC');
        $contract = EmptyLegContract::query()->create([
            'empty_leg_booking_id' => $bookingId,
            'contract_uuid' => (string) Str::uuid(),
            'status' => 'signed',
            'template_version' => 'a1-approved-fixture-v1',
            'current_document_version' => $currentVersion,
            'snapshot' => ['fixture' => true],
            'generated_at' => $signedAt,
            'signed_at' => $signedAt,
        ]);
        $snapshot = ['fixture' => true];
        $signedPdf = "%PDF-1.7\nA1 synthetic signed fixture\n%%EOF";
        $signedPath = 'contracts/empty-legs/'.$contract->contract_uuid.'/v'.$signedVersion.'/signed.pdf';
        Storage::disk('charter_private')->put($signedPath, $signedPdf);
        EmptyLegContractDocument::query()->create([
            'contract_id' => $contract->id,
            'version' => $signedVersion,
            'template_version' => 'a1-approved-fixture-v1',
            'snapshot' => $snapshot,
            'snapshot_sha256' => hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
            'docusign_envelope_id' => 'a1-test-envelope-'.Str::lower(Str::random(24)),
            'signature_status' => 'completed',
            'signer_user_id' => $clientId,
            'generated_at' => $signedAt,
            'sent_for_signature_at' => $signedAt,
            'signed_at' => $signedAt,
            'signed_pdf_private_path' => $signedPath,
            'signed_pdf_sha256' => hash('sha256', $signedPdf),
        ]);
    }

    public function test_test_payments_run_in_production_app_environment_while_live_payment_gate_stays_closed(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        config([
            'financial_environment.environment' => 'live',
            'empty_legs.bookings_enabled' => true,
            'empty_legs.payments_enabled' => true,
            'empty_legs.test_payments_enabled' => true,
            'empty_legs.live_payments_enabled' => false,
        ]);

        $test = $this->publishedTest();
        $testClient = $this->client();
        $this->authorizeClient($testClient);
        $this->withToken(TokenApi::issue($testClient));
        $testBooking = (int) $this->postJson('/api/v1/client/empty-legs/'.$test->id.'/bookings', ['quantity' => 1],
            ['Idempotency-Key' => 'prod-test-hold-'.Str::uuid()])->assertCreated()->json('booking.id');
        $testPath = '/api/v1/client/empty-leg-bookings/'.$testBooking;
        $this->putJson($testPath.'/passengers', ['passengers' => [['full_name' => 'Production TEST passenger']]])->assertOk();
        $testPayment = $this->postJson($testPath.'/payment-intents', ['purpose' => 'deposit'],
            ['Idempotency-Key' => 'prod-test-payment-'.Str::uuid()])->assertCreated()
            ->assertJsonPath('payment.payment_mode', 'test');
        $testAttempt = EmptyLegPaymentAttempt::query()->where('uuid', $testPayment->json('payment.id'))->firstOrFail();
        self::assertSame('test', $testAttempt->stripe_mode);
        self::assertSame('test', $testAttempt->financial_scope);
        self::assertFalse((bool) $testAttempt->livemode);
        self::assertStringStartsWith('pi_test_', (string) $testAttempt->stripe_payment_intent_id);
        $testIntent = $this->gateway->retrievePaymentIntent((string) $testAttempt->stripe_payment_intent_id, 'test');
        $testIntent->status = 'succeeded';
        $testIntent->amount_received = $testIntent->amount;
        app(EmptyLegPaymentWebhookService::class)->applyIntent(
            $testIntent, 'payment_intent.succeeded', 'evt_prod_test_'.Str::uuid(), now('UTC')->timestamp,
            'webhook', null, false,
        );
        $this->assertDatabaseHas('empty_leg_bookings', [
            'id' => $testBooking, 'is_test' => true, 'financial_status' => 'partially_paid',
        ]);
        $this->assertDatabaseCount('reservations', 0);
        $this->assertDatabaseCount('payments', 0);

        $live = $this->publishedLive();
        $liveClient = $this->client();
        $this->withToken(TokenApi::issue($liveClient));
        $liveBooking = (int) $this->postJson('/api/v1/client/empty-legs/'.$live->id.'/bookings', ['quantity' => 1],
            ['Idempotency-Key' => 'prod-live-hold-'.Str::uuid()])->assertCreated()->json('booking.id');
        $livePath = '/api/v1/client/empty-leg-bookings/'.$liveBooking;
        $this->putJson($livePath.'/passengers', ['passengers' => [['full_name' => 'Commercial passenger']]])->assertOk();
        $this->postJson($livePath.'/payment-intents', ['purpose' => 'deposit'],
            ['Idempotency-Key' => 'prod-live-payment-'.Str::uuid()])->assertServiceUnavailable()
            ->assertJsonPath('code', 'EMPTY_LEG_PAYMENTS_UNAVAILABLE');
        self::assertCount(1, $this->gateway->createdParameters);
        self::assertSame(0, EmptyLegPaymentAttempt::query()->where('booking_id', $liveBooking)->count());
    }

    public function test_test_switch_and_credentials_fail_closed_and_revoked_account_cannot_start_payment(): void
    {
        $test = $this->publishedTest();
        $client = $this->client();
        $this->authorizeClient($client);
        $this->withToken(TokenApi::issue($client));
        $bookingId = (int) $this->postJson('/api/v1/client/empty-legs/'.$test->id.'/bookings', ['quantity' => 1],
            ['Idempotency-Key' => 'a1-test-switch-'.Str::uuid()])->assertCreated()->json('booking.id');
        $path = '/api/v1/client/empty-leg-bookings/'.$bookingId;
        $this->putJson($path.'/passengers', ['passengers' => [['full_name' => 'Synthetic Passenger']]])->assertOk();

        config(['empty_legs.test_payments_enabled' => false]);
        $availability = $this->getJson($path.'/payment-availability');
        $this->assertSame(200, $availability->status(), json_encode($availability->json()));
        $availability->assertJsonPath('availability.payments_available', false)
            ->assertJsonPath('availability.actions', [])->assertJsonPath('availability.stripe_publishable_key', null)
            ->assertJsonFragment(['test_payments_disabled']);
        $this->postJson($path.'/payment-intents', ['purpose' => 'deposit'], ['Idempotency-Key' => 'test-off-'.Str::uuid()])->assertServiceUnavailable();
        config(['empty_legs.test_payments_enabled' => true, 'services.stripe.test_secret' => '', 'services.stripe.test_publishable' => '']);
        $this->getJson($path.'/payment-availability')->assertOk()->assertJsonPath('availability.actions', [])
            ->assertJsonPath('availability.stripe_publishable_key', null)
            ->assertJsonPath('availability.unavailable_reasons', ['stripe_test_secret_required', 'stripe_test_publishable_key_required']);
        config(['services.stripe.test_secret' => 'sk_live_wrong_mode', 'services.stripe.test_publishable' => 'pk_live_wrong_mode']);
        $this->getJson($path.'/payment-availability')->assertOk()->assertJsonPath('availability.actions', [])
            ->assertJsonPath('availability.unavailable_reasons', ['stripe_test_secret_required', 'stripe_test_publishable_key_required']);

        config(['services.stripe.test_secret' => 'sk_test_isolationfakeonly', 'services.stripe.test_publishable' => 'pk_test_isolationfakeonly']);
        EmptyLegTestAccount::query()->where('user_id', $client->id)->update(['active' => false]);
        $this->getJson($path.'/payment-availability')->assertNotFound();
        $this->postJson($path.'/payment-intents', ['purpose' => 'deposit'], ['Idempotency-Key' => 'test-revoked-'.Str::uuid()])->assertNotFound();
        $this->assertDatabaseMissing('empty_leg_payment_attempts', ['booking_id' => $bookingId]);
    }

    public function test_cross_mode_webhooks_are_recorded_for_review_without_settling(): void
    {
        $test = $this->publishedTest();
        $client = $this->client();
        $this->authorizeClient($client);
        $this->withToken(TokenApi::issue($client));
        $bookingId = (int) $this->postJson('/api/v1/client/empty-legs/'.$test->id.'/bookings', ['quantity' => 1],
            ['Idempotency-Key' => 'a1-test-cross-webhook-'.Str::uuid()])->assertCreated()->json('booking.id');
        $path = '/api/v1/client/empty-leg-bookings/'.$bookingId;
        $this->putJson($path.'/passengers', ['passengers' => [['full_name' => 'Synthetic Passenger']]])->assertOk();
        $created = $this->postJson($path.'/payment-intents', ['purpose' => 'deposit'], ['Idempotency-Key' => 'test-cross-webhook-'.Str::uuid()])
            ->assertCreated()->json('payment');
        $attempt = EmptyLegPaymentAttempt::query()->where('uuid', $created['id'])->firstOrFail();
        $intent = $this->gateway->retrievePaymentIntent((string) $attempt->stripe_payment_intent_id, 'test');
        $intent->livemode = true;
        $intent->status = 'succeeded';
        $intent->amount_received = $intent->amount;
        app(EmptyLegPaymentWebhookService::class)->applyIntent($intent, 'payment_intent.succeeded', 'evt_test_as_live_'.Str::uuid(),
            now('UTC')->timestamp, 'test_webhook', null, true);
        $this->assertDatabaseHas('empty_leg_payment_attempts', ['id' => $attempt->id,
            'stripe_mode' => 'test', 'financial_scope' => 'test', 'amount_received_minor' => 0]);
        $this->assertDatabaseHas('empty_leg_bookings', ['id' => $bookingId, 'is_test' => true, 'paid_minor' => 0]);
    }

    public function test_empty_leg_docusign_webhooks_reject_cross_scope_and_charter_route_rejects_empty_leg_envelopes(): void
    {
        $test = $this->publishedTest();
        $client = $this->client();
        $this->authorizeClient($client);
        $this->withToken(TokenApi::issue($client));
        $bookingId = (int) $this->postJson('/api/v1/client/empty-legs/'.$test->id.'/bookings', ['quantity' => 1],
            ['Idempotency-Key' => 'docusign-isolation-booking-'.Str::uuid()])->assertCreated()->json('booking.id');
        $booking = \App\Modelos\EmptyLegBooking::query()->findOrFail($bookingId);
        $snapshot = ['signature' => ['required_roles' => ['client'], 'signers' => [
            ['role' => 'client', 'recipient_id' => '1', 'routing_order' => '1'],
        ]]];
        $contract = EmptyLegContract::query()->create([
            'empty_leg_booking_id' => $bookingId, 'contract_uuid' => (string) Str::uuid(), 'status' => 'sent_for_signature',
            'template_version' => 'a1-docusign-isolation-v1', 'current_document_version' => 1, 'snapshot' => $snapshot,
            'sent_for_signature_at' => now(),
        ]);
        $document = EmptyLegContractDocument::query()->create([
            'contract_id' => $contract->id, 'version' => 1, 'template_version' => $contract->template_version,
            'snapshot' => $snapshot, 'snapshot_sha256' => hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
            'docusign_envelope_id' => 'a1-empty-leg-envelope-'.Str::lower(Str::random(20)), 'signer_user_id' => $client->id,
            'signature_status' => 'sent',
        ]);
        $payload = ['data' => ['envelopeId' => $document->docusign_envelope_id, 'status' => 'sent', 'accountId' => 'test-account']];
        config()->set('services.empty_leg_docusign.test.webhook_secret', 'test-hmac-secret');
        config()->set('services.empty_leg_docusign.test.account_id', 'test-account');
        config()->set('services.empty_leg_docusign.live.webhook_secret', 'live-hmac-secret');
        config()->set('services.empty_leg_docusign.live.account_id', 'live-account');

        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        $liveSignature = base64_encode(hash_hmac('sha256', $json, 'live-hmac-secret', true));
        $this->call('POST', '/api/v1/empty-legs/docusign/live/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_DOCUSIGN_SIGNATURE_1' => $liveSignature,
        ], $json)->assertStatus(409)->assertJsonPath('code', 'EMPTY_LEG_DOCUSIGN_SCOPE_MISMATCH');
        $this->assertSame('sent_for_signature', $contract->fresh()->status);
        $this->assertSame('sent', $document->fresh()->signature_status);

        $wrongAccountPayload = ['data' => [...$payload['data'], 'accountId' => 'different-test-account']];
        $wrongAccountJson = json_encode($wrongAccountPayload, JSON_THROW_ON_ERROR);
        $testSignature = base64_encode(hash_hmac('sha256', $wrongAccountJson, 'test-hmac-secret', true));
        $this->call('POST', '/api/v1/empty-legs/docusign/test/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_DOCUSIGN_SIGNATURE_1' => $testSignature,
        ], $wrongAccountJson)->assertStatus(409)->assertJsonPath('code', 'EMPTY_LEG_DOCUSIGN_ACCOUNT_MISMATCH');
        $this->assertSame('sent', $document->fresh()->signature_status);

        config()->set('services.docusign.webhook_secret', 'charter-hmac-secret');
        $charterSignature = base64_encode(hash_hmac('sha256', $json, 'charter-hmac-secret', true));
        $this->call('POST', '/api/v1/public/docusign/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_DOCUSIGN_SIGNATURE_1' => $charterSignature,
        ], $json)->assertStatus(409)->assertJsonPath('code', 'EMPTY_LEG_DOCUSIGN_WRONG_WEBHOOK');
        $this->assertSame('sent_for_signature', $contract->fresh()->status);
        $this->assertTrue((bool) $booking->fresh()->is_test);
    }

    public function test_empty_leg_json_sim_event_names_and_signature_n_headers_are_supported(): void
    {
        $controller = (new \ReflectionClass(\App\Http\Controladores\DocuSignWebhookControlador::class))->newInstanceWithoutConstructor();
        $extract = new \ReflectionMethod($controller, 'extractEmptyLegStatus');
        $extract->setAccessible(true);
        foreach ([
            'envelope-completed' => 'completed', 'envelope-declined' => 'declined',
            'envelope-voided' => 'voided', 'recipient-completed' => 'recipient_completed',
            'recipient-declined' => 'recipient_declined',
        ] as $event => $expected) {
            self::assertSame($expected, $extract->invoke($controller, ['event' => $event]));
        }

        $profiles = $this->createMock(EmptyLegDocuSignProfileResolver::class);
        $profiles->method('webhookSecrets')->with('test')->willReturn(['first-synthetic-hmac-key', 'second-synthetic-hmac-key']);
        $profiles->method('accountMatchesWebhook')->with('test', self::callback(fn (array $payload): bool => data_get($payload, 'data.accountId') === 'test-account'))->willReturn(true);
        $this->app->instance(EmptyLegDocuSignProfileResolver::class, $profiles);
        $json = json_encode(['event' => 'envelope-completed', 'data' => [
            'accountId' => 'test-account', 'envelopeId' => 'unknown-synthetic-envelope',
        ]], JSON_THROW_ON_ERROR);
        $secondSignature = base64_encode(hash_hmac('sha256', $json, 'second-synthetic-hmac-key', true));
        $this->call('POST', '/api/v1/empty-legs/docusign/test/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_DOCUSIGN_SIGNATURE_2' => $secondSignature,
        ], $json)->assertNotFound()->assertJsonPath('code', 'EMPTY_LEG_DOCUSIGN_ENVELOPE_UNKNOWN');

        $this->call('POST', '/api/v1/empty-legs/docusign/test/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_DOCUSIGN_SIGNATURE_2' => 'invalid-signature',
        ], $json)->assertUnauthorized()->assertJsonPath('code', 'INVALID_EMPTY_LEG_DOCUSIGN_WEBHOOK_SIGNATURE');

        $tampered = str_replace('unknown-synthetic-envelope', 'other-synthetic-envelope', $json);
        $this->call('POST', '/api/v1/empty-legs/docusign/test/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_DOCUSIGN_SIGNATURE_2' => $secondSignature,
        ], $tampered)->assertUnauthorized();
    }

    public function test_test_webhook_cannot_settle_a_live_attempt(): void
    {
        $live = $this->publishedLive();
        $client = $this->client();
        $this->withToken(TokenApi::issue($client));
        $bookingId = (int) $this->postJson('/api/v1/client/empty-legs/'.$live->id.'/bookings', ['quantity' => 1],
            ['Idempotency-Key' => 'a1-live-cross-webhook-'.Str::uuid()])->assertCreated()->json('booking.id');
        $path = '/api/v1/client/empty-leg-bookings/'.$bookingId;
        $this->putJson($path.'/passengers', ['passengers' => [['full_name' => 'Live Passenger']]])->assertOk();
        $this->acceptSyntheticTerms(\App\Modelos\EmptyLegBooking::query()->findOrFail($bookingId));
        $created = $this->postJson($path.'/payment-intents', ['purpose' => 'full'], ['Idempotency-Key' => 'live-cross-webhook-'.Str::uuid()])
            ->assertCreated()->json('payment');
        $attempt = EmptyLegPaymentAttempt::query()->where('uuid', $created['id'])->firstOrFail();
        $intent = $this->gateway->retrievePaymentIntent((string) $attempt->stripe_payment_intent_id, 'live');
        $intent->status = 'succeeded';
        $intent->amount_received = $intent->amount;
        app(EmptyLegPaymentWebhookService::class)->applyIntent($intent, 'payment_intent.succeeded', 'evt_test_into_live_'.Str::uuid(),
            now('UTC')->timestamp, 'test_webhook', null, false);
        $this->assertDatabaseHas('empty_leg_payment_attempts', ['id' => $attempt->id, 'stripe_mode' => 'live',
            'financial_scope' => 'live', 'status' => 'requires_action', 'amount_received_minor' => 0]);
        $this->assertDatabaseHas('empty_leg_bookings', ['id' => $bookingId, 'is_test' => false, 'paid_minor' => 0]);
    }

    public function test_test_refund_uses_only_the_test_gateway_and_keeps_charter_tables_untouched(): void
    {
        $test = $this->publishedTest();
        $client = $this->client();
        $this->authorizeClient($client);
        $this->withToken(TokenApi::issue($client));
        $bookingId = (int) $this->postJson('/api/v1/client/empty-legs/'.$test->id.'/bookings', ['quantity' => 1],
            ['Idempotency-Key' => 'a1-test-refund-'.Str::uuid()])->assertCreated()->json('booking.id');
        $path = '/api/v1/client/empty-leg-bookings/'.$bookingId;
        $this->putJson($path.'/passengers', ['passengers' => [['full_name' => 'Synthetic Passenger']]])->assertOk();
        $created = $this->postJson($path.'/payment-intents', ['purpose' => 'full'], ['Idempotency-Key' => 'test-refund-payment-'.Str::uuid()])
            ->assertCreated()->json('payment');
        $attempt = EmptyLegPaymentAttempt::query()->where('uuid', $created['id'])->firstOrFail();
        $intent = $this->gateway->retrievePaymentIntent((string) $attempt->stripe_payment_intent_id, 'test');
        $intent->status = 'succeeded';
        $intent->amount_received = $intent->amount;
        app(EmptyLegPaymentWebhookService::class)->applyIntent($intent, 'payment_intent.succeeded', 'evt_test_refund_paid_'.Str::uuid(),
            now('UTC')->timestamp, 'test_webhook', null, false);

        $admin = Usuario::factory()->create(['role' => 'admin']);
        $this->grantAllEmptyLegPermissions($admin);
        config(['empty_legs.financial_admin_user_ids' => [$admin->id]]);
        $this->withToken(TokenApi::issue($admin))->postJson('/api/v1/admin/empty-leg-payments/'.$created['id'].'/refunds',
            ['amount_minor' => (int) $created['amount_requested_minor'], 'reason' => 'Cancelación de prueba autorizada'],
            ['Idempotency-Key' => 'test-refund-request-'.Str::uuid()])->assertStatus(202)->assertJsonPath('refund.status', 'succeeded');
        $this->assertDatabaseHas('empty_leg_refunds', ['payment_attempt_id' => $attempt->id, 'status' => 'succeeded']);
        $this->assertDatabaseHas('empty_leg_payment_attempts', ['id' => $attempt->id, 'stripe_mode' => 'test', 'financial_scope' => 'test', 'livemode' => false]);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('reservations', 0);
    }

    public function test_signed_test_webhook_settles_only_its_test_attempt(): void
    {
        $test = $this->publishedTest();
        $client = $this->client();
        $this->authorizeClient($client);
        $this->withToken(TokenApi::issue($client));
        $bookingId = (int) $this->postJson('/api/v1/client/empty-legs/'.$test->id.'/bookings', ['quantity' => 1],
            ['Idempotency-Key' => 'a1-test-signed-webhook-'.Str::uuid()])->assertCreated()->json('booking.id');
        $path = '/api/v1/client/empty-leg-bookings/'.$bookingId;
        $this->putJson($path.'/passengers', ['passengers' => [['full_name' => 'Synthetic Passenger']]])->assertOk();
        $created = $this->postJson($path.'/payment-intents', ['purpose' => 'full'], ['Idempotency-Key' => 'test-signed-webhook-'.Str::uuid()])
            ->assertCreated()->json('payment');
        $attempt = EmptyLegPaymentAttempt::query()->where('uuid', $created['id'])->firstOrFail();
        $intent = $this->gateway->retrievePaymentIntent((string) $attempt->stripe_payment_intent_id, 'test');
        $intent->status = 'succeeded';
        $intent->amount_received = $intent->amount;
        $payload = json_encode(['id' => 'evt_test_signed_'.Str::uuid(), 'object' => 'event', 'created' => now('UTC')->timestamp,
            'livemode' => false, 'type' => 'payment_intent.succeeded', 'data' => ['object' => $intent]], JSON_THROW_ON_ERROR);
        $timestamp = now('UTC')->timestamp;
        $signature = 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, 'whsec_test_isolation_fake_only');
        try {
            $signedEvent = \Stripe\Webhook::constructEvent($payload, $signature, 'whsec_test_isolation_fake_only');
        } catch (\Throwable $exception) {
            self::fail('The SDK could not verify the generated test webhook: '.$exception->getMessage().' '.$exception->getTraceAsString());
        }
        self::assertFalse($signedEvent->livemode);
        $webhookResponse = $this->call('POST', '/api/v1/webhooks/stripe', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => $signature,
        ], $payload);
        self::assertSame(200, $webhookResponse->getStatusCode(),
            'Empty Legs TEST webhook rejected: '.json_encode($webhookResponse->json(), JSON_UNESCAPED_SLASHES));
        $this->assertDatabaseHas('empty_leg_payment_attempts', ['id' => $attempt->id, 'status' => 'succeeded',
            'stripe_mode' => 'test', 'financial_scope' => 'test', 'livemode' => false]);
        $this->assertDatabaseHas('empty_leg_bookings', ['id' => $bookingId, 'is_test' => true, 'financial_status' => 'paid']);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('reservations', 0);
    }

    public function test_public_aircraft_preview_excludes_synthetic_aircraft(): void
    {
        $test = $this->publishedTest();
        $registration = (string) $test->aircraft->registration;
        $this->getJson('/api/v1/public/aircraft-preview')->assertOk()->assertJsonMissing(['registration' => $registration]);
    }

    public function test_test_provider_cannot_read_another_provider_test_leg_or_continue_after_revocation(): void
    {
        $first = $this->publishedTest();
        $second = $this->publishedTest();
        $provider = $first->provider;
        $this->withToken(TokenApi::issue($provider->user));
        $this->getJson('/api/v1/operator/empty-legs')->assertOk()->assertJsonFragment(['id' => $first->id])->assertJsonMissing(['id' => $second->id]);
        $this->getJson('/api/v1/operator/empty-legs/'.$second->id)->assertNotFound();
        $this->getJson('/api/v1/operator/empty-legs/'.$first->id.'/financial-summary')->assertOk()
            ->assertJsonPath('financial_scope', 'test')
            ->assertJsonPath('currencies.MXN.booking_count', 0)
            ->assertJsonPath('currencies.MXN.received_minor', 0);

        EmptyLegTestProvider::query()->where('provider_id', $provider->id)->update(['active' => false]);
        $this->getJson('/api/v1/operator/empty-legs/'.$first->id)->assertNotFound();
        $this->postJson('/api/v1/operator/empty-legs/'.$first->id.'/archive')->assertNotFound();
    }

    public function test_provider_leg_summary_returns_zeroes_for_owned_test_and_live_publications_without_bookings(): void
    {
        $test = $this->publishedTest();
        $live = $this->publishedLive();
        $token = TokenApi::issue($test->provider->user);

        $this->withToken($token)->getJson('/api/v1/operator/empty-legs/'.$test->id.'/financial-summary')
            ->assertOk()->assertJsonPath('financial_scope', 'test')->assertJsonPath('is_test', true)
            ->assertJsonPath('currencies.MXN.booking_count', 0)->assertJsonPath('currencies.USD.booking_count', 0)
            ->assertJsonPath('currencies.MXN.received_minor', 0)->assertJsonPath('currencies.MXN.outstanding_minor', 0);
        $this->withToken(TokenApi::issue($live->provider->user))->getJson('/api/v1/operator/empty-legs/'.$live->id.'/financial-summary')
            ->assertOk()->assertJsonPath('financial_scope', 'live')->assertJsonPath('is_test', false)
            ->assertJsonPath('currencies.MXN.booking_count', 0)->assertJsonPath('currencies.MXN.received_minor', 0);
    }

    public function test_provider_general_financial_summary_keeps_test_and_live_totals_in_separate_buckets(): void
    {
        $test = $this->publishedTest();
        $provider = $test->provider;
        $liveDraft = $this->legForProvider((int) $provider->id, false);
        $live = app(EmptyLegService::class)->transition((int) $provider->id, (int) $liveDraft->id, EmptyLegPublicationStatus::Published, null);

        $testClient = $this->client();
        $this->authorizeClient($testClient);
        $this->withToken(TokenApi::issue($testClient))->postJson('/api/v1/client/empty-legs/'.$test->id.'/bookings', ['quantity' => 1],
            ['Idempotency-Key' => 'scope-summary-test-'.Str::uuid()])->assertCreated();
        $liveClient = $this->client();
        $this->withToken(TokenApi::issue($liveClient))->postJson('/api/v1/client/empty-legs/'.$live->id.'/bookings', ['quantity' => 1],
            ['Idempotency-Key' => 'scope-summary-live-'.Str::uuid()])->assertCreated();

        $summary = $this->withToken(TokenApi::issue($provider->user))->getJson('/api/v1/operator/empty-legs/financial-summary')->assertOk();
        $summary->assertJsonPath('financial_scopes.test.financial_scope', 'test')
            ->assertJsonPath('financial_scopes.test.currencies.MXN.booking_count', 1)
            ->assertJsonPath('financial_scopes.live.financial_scope', 'live')
            ->assertJsonPath('financial_scopes.live.currencies.MXN.booking_count', 1);
    }

    public function test_revoked_test_access_cannot_read_test_summary_and_foreign_publication_remains_hidden(): void
    {
        $test = $this->publishedTest();
        $provider = $test->provider;
        $token = TokenApi::issue($provider->user);
        $foreignTest = $this->publishedTest();

        $this->withToken($token)->getJson('/api/v1/operator/empty-legs/'.$foreignTest->id.'/financial-summary')->assertNotFound();
        EmptyLegTestProvider::query()->where('provider_id', $provider->id)->update(['active' => false]);
        $this->withToken($token)->getJson('/api/v1/operator/empty-legs/'.$test->id.'/financial-summary')->assertForbidden();
    }
}
