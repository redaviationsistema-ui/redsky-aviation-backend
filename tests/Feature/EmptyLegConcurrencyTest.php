<?php

namespace Tests\Feature;

use App\Enumeraciones\EmptyLegPublicationStatus;
use App\Modelos\Aeronave;
use App\Modelos\AircraftAvailabilityBlock;
use App\Modelos\EmptyLeg;
use App\Modelos\EmptyLegBooking;
use App\Modelos\EmptyLegContract;
use App\Modelos\EmptyLegContractDocument;
use App\Modelos\EmptyLegPaymentAttempt;
use App\Modelos\Proveedor;
use App\Modelos\EmptyLegRefund;
use App\Modelos\Reserva;
use App\Modelos\SolicitudVuelo;
use App\Modelos\TokenApi;
use App\Modelos\Usuario;
use App\Servicios\EmptyLegs\EmptyLegPaymentGateway;
use App\Servicios\EmptyLegs\EmptyLegPaymentWebhookService;
use App\Servicios\EmptyLegs\EmptyLegService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\A1PreparedSchemaGuard;
use Tests\Support\ConcurrentFakeEmptyLegPaymentGateway;
use Tests\Support\EmptyLegBookingFixtures;
use Tests\Support\FinancialPermissionTestSupport;
use Tests\TestCase;

class EmptyLegConcurrencyTest extends TestCase
{
    use EmptyLegBookingFixtures {
        provider as private createProviderFixture;
        leg as private createLegFixture;
        client as private createClientFixture;
    }
    use FinancialPermissionTestSupport;

    private array $fixtureLegIds = [];
    private array $fixtureAircraftIds = [];
    private array $fixtureProviderIds = [];
    private array $fixtureProviderUserIds = [];
    private array $fixtureAirportIds = [];
    private array $fixtureUserIds = [];
    private array $fixtureBookingIds = [];
    private array $fixtureReservationIds = [];
    private array $fixtureFlightRequestIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('EMPTY_LEG_CONCURRENCY_TEST') !== '1' || DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Opt in with a dedicated, already migrated PostgreSQL test database.');
        }
        config(['empty_legs.bookings_enabled' => true]);

        $target = DB::selectOne('select current_database() as name, current_user as user_name, current_setting(\'port\')::integer as port, current_setting(\'data_directory\') as data_directory, host(inet_server_addr()) as host, case when inet_server_addr() is null then 1 else 0 end as socket');
        if (getenv('KEVIN_PGSQL_ISOLATED') === '1') {
            $this->assertSame('uber_aviones_kevin_test', $target->name);
            $this->assertSame('kevin_test', $target->user_name);
            $this->assertSame(5432, (int) $target->port);
            $this->assertSame('/var/lib/postgresql/data', $target->data_directory);
            $this->assertSame(0, (int) $target->socket);
        } else {
            $this->assertSame('empty_legs_8a_concurrency', $target->name);
            $this->assertSame('empty_legs_concurrency_test', $target->user_name);
            $this->assertSame('127.0.0.1', $target->host);
            $this->assertSame(55439, (int) $target->port);
            $this->assertSame(0, (int) $target->socket);
            $this->assertStringStartsWith('/tmp/skygroup-empty-leg-concurrency.', $target->data_directory);
            $this->assertSame('1', getenv('EMPTY_LEG_CONCURRENCY_ISOLATED'));
        }
        $this->assertFalse(A1PreparedSchemaGuard::enabled());
        $this->assertTrue(app()->environment('testing'));
    }

    protected function tearDown(): void
    {
        try {
            $this->deleteSyntheticFixtures();
        } finally {
            parent::tearDown();
        }
    }

    protected function provider(): Proveedor
    {
        $provider = $this->createProviderFixture();
        $this->fixtureProviderIds[] = (int) $provider->id;
        if ($provider->user_id !== null) $this->fixtureProviderUserIds[] = (int) $provider->user_id;

        return $provider;
    }

    protected function leg(int $seats = 3, int $deposit = 50, int $price = 245000): EmptyLeg
    {
        $leg = $this->createLegFixture($seats, $deposit, $price);
        $this->fixtureLegIds[] = (int) $leg->id;
        $this->fixtureAircraftIds[] = (int) $leg->aircraft_id;
        $this->fixtureProviderIds[] = (int) $leg->provider_id;
        $this->fixtureAirportIds = array_merge($this->fixtureAirportIds, [
            (int) $leg->origin_airport_id, (int) $leg->destination_airport_id,
        ]);

        return $leg;
    }

    protected function client(): Usuario
    {
        $client = $this->createClientFixture();
        $this->fixtureUserIds[] = (int) $client->id;

        return $client;
    }

    public static function seatRaces(): array
    {
        return [
            'last seat' => [1, 1, false],
            'two multi-seat requests' => [3, 2, false],
            'same idempotency key' => [3, 2, true],
        ];
    }

    #[DataProvider('seatRaces')]
    public function test_two_independent_clients_contend_for_the_same_window(int $seats, int $quantity, bool $replay): void
    {
        $leg = $this->published($seats);
        $first = $this->holdPayload($leg, $quantity);
        $second = $replay ? $first : $this->holdPayload($leg, $quantity);

        [$left, $right] = $this->race($leg, $first, $second);
        $this->assertSame(201, $left['status']);
        $this->assertSame($replay ? 201 : 409, $right['status']);
        $this->assertSame(1, $leg->publication->bookings()->count());
        $this->assertSame(1, $leg->protection()->count());
        if ($replay) {
            $this->assertSame($left['booking_id'], $right['booking_id']);
        } else {
            $this->assertSame('EMPTY_LEG_INSUFFICIENT_SEATS', $right['code']);
            $this->assertSame($seats - $quantity, $right['inventory']['available_seats']);
        }
    }

    public function test_permanent_delete_racing_with_publish_cannot_delete_an_active_publication(): void
    {
        $leg = $this->leg(2);
        $providerToken = TokenApi::issue($leg->provider->user);

        [$deletion, $publication] = $this->race($leg,
            ['permanent_delete_id' => $leg->id, 'provider_token' => $providerToken],
            ['publish_leg_id' => $leg->id, 'provider_token' => $providerToken]);

        if ($deletion['status'] === 200) {
            $this->assertSame(404, $publication['status']);
            $this->assertDatabaseMissing('empty_legs', ['id' => $leg->id]);
            $this->assertDatabaseHas('audit_logs', [
                'action' => 'empty_leg.permanently_deleted', 'entity_id' => (string) $leg->id,
            ]);

            return;
        }

        $this->assertSame(409, $deletion['status']);
        $this->assertSame(200, $publication['status']);
        $this->assertDatabaseHas('empty_legs', ['id' => $leg->id]);
        $this->assertDatabaseHas('empty_leg_publications', [
            'empty_leg_id' => $leg->id, 'status' => 'published',
        ]);
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'empty_leg.permanently_deleted', 'entity_id' => (string) $leg->id,
        ]);
    }

    public function test_parallel_payment_intents_are_idempotent_and_only_one_attempt_is_active(): void
    {
        $leg = $this->published(4);
        [$bookingId, $token] = $this->heldPaymentBooking($leg);

        [$sameLeft, $sameRight] = $this->race($leg,
            $this->paymentPayload($bookingId, $token, 'payment-race-same-key', 'deposit'),
            $this->paymentPayload($bookingId, $token, 'payment-race-same-key', 'deposit'));
        $this->assertSame(201, $sameLeft['status'], json_encode($sameLeft, JSON_THROW_ON_ERROR));
        $this->assertSame(201, $sameRight['status'], json_encode($sameRight, JSON_THROW_ON_ERROR));
        $this->assertSame($sameLeft['payment_id'], $sameRight['payment_id']);
        $this->assertSame(1, DB::table('empty_leg_payment_attempts')->where('booking_id', $bookingId)
            ->whereIn('status', ['creating', 'pending', 'requires_action', 'processing'])->count());

        [$secondBookingId, $secondToken] = $this->heldPaymentBooking($leg);
        [$differentLeft, $differentRight] = $this->race($leg,
            $this->paymentPayload($secondBookingId, $secondToken, 'payment-race-deposit-key', 'deposit'),
            $this->paymentPayload($secondBookingId, $secondToken, 'payment-race-full-key', 'full'));
        $this->assertEqualsCanonicalizing([201, 409], [$differentLeft['status'], $differentRight['status']]);
        $this->assertSame('PAYMENT_ATTEMPT_IN_PROGRESS', ($differentLeft['status'] === 409 ? $differentLeft : $differentRight)['code']);
        $this->assertSame(1, DB::table('empty_leg_payment_attempts')->where('booking_id', $secondBookingId)
            ->whereIn('status', ['creating', 'pending', 'requires_action', 'processing'])->count());
    }

    public function test_balance_payment_race_confirms_once_and_keeps_the_shared_aircraft_block(): void
    {
        config(['empty_legs.balance_due_days' => 30]);
        $leg = $this->published(2);
        [$bookingId, $token] = $this->heldPaymentBooking($leg);
        [$created] = $this->race($leg,
            $this->paymentPayload($bookingId, $token, 'balance-race-deposit', 'deposit'),
            $this->paymentPayload($bookingId, $token, 'balance-race-deposit', 'deposit'));
        $attempt = EmptyLegPaymentAttempt::query()->where('uuid', $created['payment_id'])->firstOrFail();
        $this->assertSame('deposit', $attempt->purpose->value);
        $eventId = 'evt_payment_balance_race_'.Str::uuid();
        $intent = (object) [
            'id' => $attempt->stripe_payment_intent_id, 'status' => 'succeeded',
            'amount' => (int) $attempt->amount_requested_minor, 'amount_received' => (int) $attempt->amount_requested_minor,
            'currency' => strtolower((string) $attempt->currency), 'livemode' => (bool) $attempt->livemode, 'created' => now('UTC')->timestamp,
            'metadata' => (object) [
                'domain' => 'empty_leg', 'booking_id' => (string) $bookingId,
                'payment_attempt_id' => (string) $attempt->uuid, 'purpose' => 'deposit',
                'payment_mode' => (string) $attempt->stripe_mode,
                'financial_scope' => (string) $attempt->financial_scope,
            ],
        ];
        app(EmptyLegPaymentWebhookService::class)->applyIntent(
            $intent, 'payment_intent.succeeded', $eventId, now('UTC')->timestamp, 'concurrency_test',
        );
        $this->assertDatabaseHas('empty_leg_payment_reconciliations', [
            'stripe_event_id' => $eventId, 'outcome_code' => 'payment_verified',
        ]);
        $booking = EmptyLegBooking::query()->with('publication.emptyLeg.protection')->findOrFail($bookingId);
        $this->assertSame('confirmed', $booking->status->value);
        $this->assertSame('booked', $booking->publication->emptyLeg->protection->status);
        $this->persistVerifiedContractSignature($booking, (int) $booking->client_id);

        [$left, $right] = $this->race($leg,
            $this->paymentPayload($bookingId, $token, 'balance-race-key-a', 'balance'),
            $this->paymentPayload($bookingId, $token, 'balance-race-key-b', 'balance'));
        $this->assertEqualsCanonicalizing([201, 409], [$left['status'], $right['status']], json_encode([$left, $right], JSON_THROW_ON_ERROR));
        $this->assertSame('PAYMENT_ATTEMPT_IN_PROGRESS', ($left['status'] === 409 ? $left : $right)['code']);
        $this->assertSame(1, $booking->paymentAttempts()->whereIn('status', ['creating', 'pending', 'requires_action', 'processing'])->count());
        $this->assertSame('confirmed', $booking->fresh()->status->value);
        $this->assertSame('booked', $leg->protection()->firstOrFail()->status);
    }

    public function test_success_webhook_and_client_reconciliation_can_race_without_double_confirmation(): void
    {
        config(['empty_legs.balance_due_days' => 30]);
        $leg = $this->published(2);
        [$bookingId, $token] = $this->heldPaymentBooking($leg);
        [$created] = $this->race($leg,
            $this->paymentPayload($bookingId, $token, 'webhook-reconcile-seed', 'full'),
            $this->paymentPayload($bookingId, $token, 'webhook-reconcile-seed', 'full'));
        $attemptUuid = $created['payment_id'];
        $eventId = 'evt_parallel_webhook_reconcile_'.Str::uuid();

        [$webhook, $reconcile] = $this->race($leg,
            $this->eventPayload($attemptUuid, $eventId),
            [
                'leg_id' => $leg->id,
                'reconcile_booking_id' => $bookingId,
                'attempt_uuid' => $attemptUuid,
                'token' => $token,
                'remote_succeeded' => true,
            ]);

        $this->assertSame(200, $webhook['status']);
        $this->assertSame(200, $reconcile['status']);
        $booking = EmptyLegBooking::query()->with('publication.emptyLeg.protection')->findOrFail($bookingId);
        $this->assertSame('confirmed', $booking->status->value);
        $this->assertSame((int) $booking->total_minor, (int) $booking->paid_minor);
        $this->assertSame('booked', $booking->publication->emptyLeg->protection->status);
        $this->assertSame(1, DB::table('empty_leg_payment_reconciliations')->where('stripe_event_id', $eventId)->count());
        $this->assertSame(2, (int) $booking->publication->bookings()->where('status', 'confirmed')->sum('quantity'));
    }

    public function test_success_webhook_and_expiration_race_never_reacquire_expired_inventory(): void
    {
        $leg = $this->published(2);
        [$bookingId, $token] = $this->heldPaymentBooking($leg);
        [$created] = $this->race($leg,
            $this->paymentPayload($bookingId, $token, 'expiry-race-seed-'.Str::uuid(), 'full'),
            $this->paymentPayload($bookingId, $token, 'expiry-race-seed-'.Str::uuid(), 'full'));
        $attempt = EmptyLegPaymentAttempt::query()->where('uuid', $created['payment_id'])->firstOrFail();
        $expiringBooking = EmptyLegBooking::query()->findOrFail($bookingId);
        $expiringBooking->expires_at = now('UTC')->subMinute();
        $expiringBooking->save();
        $this->assertTrue($expiringBooking->fresh()->expires_at->isPast());
        $eventId = 'evt_expiry_race_'.Str::uuid();
        [$event, $expiration] = $this->race($leg,
            $this->eventPayload((string) $attempt->uuid, $eventId),
            ['leg_id' => $leg->id, 'expire_booking_id' => $bookingId]);
        $this->assertSame(200, $event['status']);
        $this->assertSame(200, $expiration['status']);
        $booking = EmptyLegBooking::query()->with('publication.emptyLeg.protection')->findOrFail($bookingId);
        $this->assertSame('expired', $booking->status->value);
        $this->assertSame(0, (int) $booking->publication->bookings()->where('status', 'confirmed')->sum('quantity'));
        $this->assertDatabaseHas('empty_leg_refunds', ['booking_id' => $bookingId, 'reason' => 'late_payment']);
    }

    public function test_success_webhook_and_cancellation_race_preserve_one_terminal_booking_outcome(): void
    {
        $leg = $this->published(2);
        [$bookingId, $token] = $this->heldPaymentBooking($leg);
        [$created] = $this->race($leg,
            $this->paymentPayload($bookingId, $token, 'cancel-race-seed-'.Str::uuid(), 'full'),
            $this->paymentPayload($bookingId, $token, 'cancel-race-seed-'.Str::uuid(), 'full'));
        $attempt = EmptyLegPaymentAttempt::query()->where('uuid', $created['payment_id'])->firstOrFail();
        $eventId = 'evt_cancel_race_'.Str::uuid();
        [$event, $cancellation] = $this->race($leg,
            $this->eventPayload((string) $attempt->uuid, $eventId),
            ['leg_id' => $leg->id, 'cancel_booking_id' => $bookingId]);
        $this->assertSame(200, $event['status']);
        $this->assertContains($cancellation['status'], [200, 409]);
        $booking = EmptyLegBooking::query()->with('publication.emptyLeg.protection')->findOrFail($bookingId);
        $this->assertContains($booking->status->value, ['confirmed', 'cancelled']);
        if ($booking->status->value === 'confirmed') {
            $this->assertSame('booked', $booking->publication->emptyLeg->protection->status);
        } else {
            $this->assertNotSame('booked', $booking->publication->emptyLeg->protection->status);
            $this->assertDatabaseHas('empty_leg_refunds', ['booking_id' => $bookingId, 'reason' => 'late_payment']);
        }
    }

    public function test_two_workers_retrying_the_same_refund_create_one_logical_refund(): void
    {
        config(['empty_legs.balance_due_days' => 30]);
        $leg = $this->published(2);
        [$bookingId, $token] = $this->heldPaymentBooking($leg);
        [$created] = $this->race($leg,
            $this->paymentPayload($bookingId, $token, 'refund-race-payment-'.Str::uuid(), 'full'),
            $this->paymentPayload($bookingId, $token, 'refund-race-payment-'.Str::uuid(), 'full'));
        $attempt = EmptyLegPaymentAttempt::query()->where('uuid', $created['payment_id'])->firstOrFail();
        $gateway = new ConcurrentFakeEmptyLegPaymentGateway;
        $this->app->instance(EmptyLegPaymentGateway::class, $gateway);
        $intent = $gateway->retrievePaymentIntent((string) $attempt->stripe_payment_intent_id);
        $intent->status = 'succeeded';
        $intent->amount_received = (int) $attempt->amount_requested_minor;
        $eventId = 'evt_refund_seed_'.Str::uuid();
        app(EmptyLegPaymentWebhookService::class)->applyIntent($intent, 'payment_intent.succeeded', $eventId,
            now('UTC')->timestamp, 'concurrency_test');

        $attempt->refresh();
        $refund = EmptyLegRefund::query()->create([
            'uuid' => (string) Str::uuid(), 'payment_attempt_id' => $attempt->id, 'booking_id' => $bookingId,
            'amount_minor' => (int) $attempt->amount_received_minor, 'currency' => $attempt->currency,
            'status' => 'pending', 'reason' => 'invalid_payment', 'stripe_idempotency_key' => 'refund-race-'.Str::uuid(),
            'requested_at' => now('UTC'),
        ]);

        [$left, $right] = $this->race($leg, ['refund_id' => $refund->id], ['refund_id' => $refund->id]);
        $this->assertSame(200, $left['status']);
        $this->assertSame(200, $right['status']);
        $refund->refresh();
        $booking = EmptyLegBooking::query()->findOrFail($bookingId);
        $this->assertSame('succeeded', $refund->status->value);
        $this->assertSame(2, (int) $refund->retry_count);
        $this->assertNotNull($refund->stripe_refund_id);
        $this->assertSame((int) $attempt->amount_received_minor, (int) $booking->refunded_minor);
        $this->assertSame('refunded', $booking->financial_status->value);
    }

    public function test_two_independent_admin_refund_requests_cannot_overbook_received_amount(): void
    {
        config(['empty_legs.balance_due_days' => 30]);
        $leg = $this->published(2);
        [$bookingId, $clientToken] = $this->heldPaymentBooking($leg);
        [$created] = $this->race($leg,
            $this->paymentPayload($bookingId, $clientToken, 'refund-cap-seed-'.Str::uuid(), 'full'),
            $this->paymentPayload($bookingId, $clientToken, 'refund-cap-seed-'.Str::uuid(), 'full'));
        $attempt = EmptyLegPaymentAttempt::query()->where('uuid', $created['payment_id'])->firstOrFail();
        $attempt->update(['status' => 'succeeded', 'stripe_status' => 'succeeded',
            'amount_received_minor' => (int) $attempt->amount_requested_minor, 'amount_received_currency' => $attempt->currency,
            'paid_at' => now('UTC')]);
        EmptyLegBooking::query()->whereKey($bookingId)->update(['paid_minor' => (int) $attempt->amount_requested_minor,
            'financial_status' => 'paid', 'status' => 'confirmed']);

        $admin = Usuario::factory()->create(['role' => 'admin']);
        $this->fixtureUserIds[] = (int) $admin->id;
        $this->grantAllEmptyLegPermissions($admin);
        $adminToken = TokenApi::issue($admin);
        $payload = fn (string $key) => ['refund_payment_uuid' => $attempt->uuid, 'booking_id' => $bookingId,
            'amount_minor' => 300000, 'financial_admin_user_id' => $admin->id, 'token' => $adminToken, 'key' => $key];
        [$left, $right] = $this->race($leg, $payload('concurrent-refund-a-'.Str::uuid()), $payload('concurrent-refund-b-'.Str::uuid()));

        $this->assertEqualsCanonicalizing([202, 422], [$left['status'], $right['status']], json_encode([$left, $right]));
        $this->assertSame(300000, (int) EmptyLegRefund::query()->where('payment_attempt_id', $attempt->id)->sum('amount_minor'));
        $this->assertSame(1, EmptyLegRefund::query()->where('payment_attempt_id', $attempt->id)->count());
        $this->assertLessThanOrEqual((int) $attempt->amount_received_minor,
            (int) EmptyLegRefund::query()->where('payment_attempt_id', $attempt->id)->sum('amount_minor'));
    }

    public static function charterRaces(): array
    {
        return ['empty leg wins' => [true], 'charter wins' => [false]];
    }

    #[DataProvider('charterRaces')]
    public function test_charter_writer_and_empty_leg_cannot_both_commit(bool $emptyLegFirst): void
    {
        $leg = $this->published(2);
        $hold = $this->holdPayload($leg, 1);
        $reservation = $this->charter($leg);
        $charter = ['reservation_id' => $reservation->id];

        [$first, $second] = $this->race($leg, ...($emptyLegFirst ? [$hold, $charter] : [$charter, $hold]));
        $this->assertSame(201, $first['status']);
        $this->assertSame(409, $second['status']);
        if ($emptyLegFirst) {
            // The charter optimistic availability check ran before PostgreSQL
            // rejected the actual paid-reservation write.
            $this->assertSame('EMPTY_LEG_AIRCRAFT_CONFLICT', $second['code']);
        }
        $this->assertSame($emptyLegFirst ? 1 : 0, $leg->publication->bookings()->count());
        $this->assertSame(1, AircraftAvailabilityBlock::query()->where('aircraft_id', $leg->aircraft_id)->count());
        $this->assertSame(! $emptyLegFirst, AircraftAvailabilityBlock::query()->where('reservation_id', $reservation->id)->exists());
    }

    private function published(int $seats): EmptyLeg
    {
        $leg = $this->leg($seats);

        return app(EmptyLegService::class)->transition($leg->provider_id, $leg->id, EmptyLegPublicationStatus::Published, null);
    }

    private function holdPayload(EmptyLeg $leg, int $quantity): array
    {
        return [
            'leg_id' => $leg->id,
            'quantity' => $quantity,
            'token' => TokenApi::issue($this->client()),
            'key' => 'race-'.Str::uuid(),
        ];
    }

    private function charter(EmptyLeg $leg): Reserva
    {
        $client = $this->client();
        $start = $leg->departure_at->setTimezone(config('app.timezone'));
        $end = $leg->arrival_at->setTimezone(config('app.timezone'));
        $flight = SolicitudVuelo::query()->create([
            'client_id' => $client->id, 'origin' => $leg->originAirport->icao, 'destination' => $leg->destinationAirport->icao,
            'departure_datetime' => $start, 'return_datetime' => $end, 'passengers' => 1, 'trip_type' => 'one_way',
            'assigned_aircraft_id' => $leg->aircraft_id, 'assigned_provider_id' => $leg->provider_id,
            'status' => 'quoted', 'currency' => 'MXN',
        ]);

        $reservation = Reserva::query()->create([
            'client_id' => $client->id, 'flight_request_id' => $flight->id,
            'provider_id' => $leg->provider_id, 'aircraft_id' => $leg->aircraft_id,
            'reservation_code' => 'RACE-'.Str::random(12), 'status' => 'pending_payment',
            'total_amount' => 100, 'currency' => 'MXN',
        ]);
        $this->fixtureFlightRequestIds[] = (int) $flight->id;
        $this->fixtureReservationIds[] = (int) $reservation->id;

        return $reservation;
    }

    private function deleteSyntheticFixtures(): void
    {
        $legIds = array_values(array_unique($this->fixtureLegIds));
        $aircraftIds = array_values(array_unique($this->fixtureAircraftIds));
        $providerIds = array_values(array_unique($this->fixtureProviderIds));
        $providerUserIds = array_values(array_unique($this->fixtureProviderUserIds));
        $airportIds = array_values(array_unique($this->fixtureAirportIds));
        $userIds = array_values(array_unique([...$this->fixtureUserIds, ...$providerUserIds]));
        $reservationIds = array_values(array_unique($this->fixtureReservationIds));
        $flightRequestIds = array_values(array_unique($this->fixtureFlightRequestIds));
        $publicationIds = $legIds === [] ? [] : DB::table('empty_leg_publications')->whereIn('empty_leg_id', $legIds)->pluck('id')->all();
        $bookingIds = $publicationIds === [] ? [] : DB::table('empty_leg_bookings')->whereIn('publication_id', $publicationIds)->pluck('id')->all();
        $bookingIds = array_values(array_unique([...$bookingIds, ...$this->fixtureBookingIds]));
        $attemptIds = $bookingIds === [] ? [] : DB::table('empty_leg_payment_attempts')->whereIn('booking_id', $bookingIds)->pluck('id')->all();

        $this->deleteSyntheticOutboxEvents($legIds, $publicationIds, $bookingIds);

        if ($bookingIds !== []) {
            DB::table('empty_leg_bookings')->whereIn('id', $bookingIds)->update(['status' => 'cancelled']);
        }
        if ($legIds !== []) {
            // Release only the synthetic inventory after its bookings are terminal.
            DB::table('aircraft_availability_blocks')->whereIn('empty_leg_id', $legIds)->update([
                'status' => 'expired', 'released_at' => now(),
            ]);
        }
        if ($bookingIds !== []) {
            // This evidence FK is RESTRICT, so it must be removed before its
            // synthetic booking. Restrict the deletion to tracked test IDs.
            DB::table('empty_leg_terms_acceptances')->whereIn('booking_id', $bookingIds)->delete();
            $contractIds = DB::table('empty_leg_contracts')->whereIn('empty_leg_booking_id', $bookingIds)->pluck('id')->all();
            if ($contractIds !== []) {
                $documentPaths = DB::table('empty_leg_contract_documents')->whereIn('contract_id', $contractIds)
                    ->whereNotNull('signed_pdf_private_path')->pluck('signed_pdf_private_path')->all();
                DB::table('empty_leg_contract_events')->whereIn('contract_id', $contractIds)->delete();
                DB::table('empty_leg_contract_documents')->whereIn('contract_id', $contractIds)->delete();
                DB::table('empty_leg_contracts')->whereIn('id', $contractIds)->delete();
                Storage::disk('charter_private')->delete($documentPaths);
            }
            DB::table('empty_leg_financial_audits')->whereIn('booking_id', $bookingIds)->delete();
            DB::table('empty_leg_refunds')->whereIn('booking_id', $bookingIds)->delete();
            if ($attemptIds !== []) {
                DB::table('empty_leg_payment_reconciliations')->whereIn('payment_attempt_id', $attemptIds)->delete();
            }
            DB::table('empty_leg_financial_exceptions')->whereIn('booking_id', $bookingIds)->delete();
            DB::table('empty_leg_reschedule_proposals')->whereIn('booking_id', $bookingIds)->delete();
            DB::table('empty_leg_passengers')->whereIn('booking_id', $bookingIds)->delete();
        }
        if ($attemptIds !== []) {
            DB::table('empty_leg_payment_attempts')->whereIn('id', $attemptIds)->delete();
        }
        if ($bookingIds !== []) {
            DB::table('empty_leg_bookings')->whereIn('id', $bookingIds)->delete();
        }
        DB::table('empty_leg_terms_versions')
            ->where('version', 'a1-synthetic-terms-v1')
            ->where('approval_reference', 'A1-FIXTURE-ONLY')
            ->where('content_sha256', hash('sha256', 'SYNTHETIC A1 FIXTURE TERMS. Not approved and never shown as real customer terms.'))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('empty_leg_terms_acceptances')
                ->whereColumn('empty_leg_terms_acceptances.terms_version_id', 'empty_leg_terms_versions.id'))
            ->delete();
        if ($legIds !== []) {
            DB::table('empty_leg_operational_completions')->whereIn('empty_leg_id', $legIds)->delete();
            DB::table('audit_logs')->where('action', 'empty_leg.permanently_deleted')
                ->whereIn('entity_id', array_map('strval', $legIds))->delete();
            DB::table('aircraft_availability_blocks')->whereIn('empty_leg_id', $legIds)->delete();
            DB::table('empty_leg_publications')->whereIn('id', $publicationIds)->delete();
            DB::table('empty_legs')->whereIn('id', $legIds)->delete();
        }
        if ($aircraftIds !== []) {
            DB::table('aircraft_availability_blocks')->whereIn('aircraft_id', $aircraftIds)->delete();
            DB::table('aircraft_availability')->whereIn('aircraft_id', $aircraftIds)->delete();
        }
        if ($reservationIds !== []) {
            DB::table('aircraft_availability_blocks')->whereIn('reservation_id', $reservationIds)->delete();
            DB::table('reservations')->whereIn('id', $reservationIds)->delete();
        }
        if ($flightRequestIds !== []) {
            DB::table('flight_requests')->whereIn('id', $flightRequestIds)->delete();
        }
        if ($aircraftIds !== []) DB::table('aircraft')->whereIn('id', $aircraftIds)->delete();
        if ($providerIds !== []) DB::table('providers')->whereIn('id', $providerIds)->delete();
        if ($airportIds !== []) DB::table('airports')->whereIn('id', $airportIds)->delete();
        if ($userIds !== []) {
            DB::table('user_financial_permissions')->where(function ($query) use ($userIds): void {
                $query->whereIn('user_id', $userIds)->orWhereIn('granted_by_user_id', $userIds);
            })->delete();
            DB::table('api_tokens')->whereIn('user_id', $userIds)->delete();
            DB::table('idempotency_keys')->whereIn('user_id', $userIds)->delete();
            DB::table('user_roles')->whereIn('user_id', $userIds)->delete();
            DB::table('users')->whereIn('id', $userIds)->delete();
        }
    }

    /** Remove outbox and delivery records only for IDs owned by this test's synthetic fixtures. */
    private function deleteSyntheticOutboxEvents(array $legIds, array $publicationIds, array $bookingIds): void
    {
        if ($legIds === [] && $publicationIds === [] && $bookingIds === []) {
            return;
        }

        $events = DB::table('empty_leg_event_outbox')->where(function ($scope) use ($legIds, $publicationIds, $bookingIds): void {
            if ($legIds !== []) $scope->where(fn ($query) => $query->where('aggregate_type', 'empty_leg')->whereIn('aggregate_id', $legIds));
            if ($publicationIds !== []) $scope->orWhere(fn ($query) => $query->where('aggregate_type', 'publication')->whereIn('aggregate_id', $publicationIds));
            if ($bookingIds !== []) $scope->orWhere(fn ($query) => $query->where('aggregate_type', 'booking')->whereIn('aggregate_id', $bookingIds));
        })->get(['event_uuid', 'event_type', 'aggregate_type', 'aggregate_id']);

        foreach ($events as $event) {
            $owned = ($event->aggregate_type === 'empty_leg' && in_array((int) $event->aggregate_id, $legIds, true))
                || ($event->aggregate_type === 'publication' && in_array((int) $event->aggregate_id, $publicationIds, true))
                || ($event->aggregate_type === 'booking' && in_array((int) $event->aggregate_id, $bookingIds, true));
            if (! $owned || ! str_starts_with((string) $event->event_type, 'empty_legs.')) {
                throw new \RuntimeException('Concurrency fixture cleanup refused an outbox event outside its exact aggregate scope.');
            }
        }

        $uuids = $events->pluck('event_uuid')->map(fn ($uuid) => (string) $uuid)->all();
        if ($uuids === []) {
            return;
        }

        DB::table('empty_leg_notification_deliveries')->whereIn('event_uuid', $uuids)->delete();
        $deleted = DB::table('empty_leg_event_outbox')->whereIn('event_uuid', $uuids)->delete();
        if ($deleted !== count($uuids)) {
            throw new \RuntimeException('Concurrency fixture cleanup did not remove exactly its recorded outbox UUIDs.');
        }
    }

    private function race(EmptyLeg $leg, array $first, array $second): array
    {
        $workers = [];
        DB::beginTransaction();
        try {
            if (isset($first['permanent_delete_id']) || isset($second['permanent_delete_id'])
                || isset($first['publish_leg_id']) || isset($second['publish_leg_id'])) {
                EmptyLeg::query()->lockForUpdate()->findOrFail($leg->id);
            } elseif (isset($first['refund_payment_uuid']) || isset($second['refund_payment_uuid'])) {
                $bookingId = (int) ($first['booking_id'] ?? $second['booking_id']);
                EmptyLegBooking::query()->lockForUpdate()->findOrFail($bookingId);
            } else {
                Aeronave::query()->lockForUpdate()->findOrFail($leg->aircraft_id);
            }

            foreach ([$first, $second] as $input) {
                $name = 'empty-leg-race-'.Str::random(12);
                $process = new Process([PHP_BINARY, base_path('tests/Support/empty_leg_concurrency_worker.php')], base_path());
                $workerEnv = [
                    'APP_ENV' => 'testing',
                    'DB_CONNECTION' => 'pgsql',
                    'DB_HOST' => explode(';', (string) config('database.connections.pgsql.host'))[0],
                    'DB_PORT' => (string) config('database.connections.pgsql.port'),
                    'DB_DATABASE' => (string) config('database.connections.pgsql.database'),
                    'DB_USERNAME' => (string) config('database.connections.pgsql.username'),
                    'DB_PASSWORD' => (string) config('database.connections.pgsql.password'),
                    'DB_URL' => '',
                    'DATABASE_URL' => '',
                    'DB_SSLMODE' => 'disable',
                    'EMPTY_LEG_BOOKINGS_ENABLED' => 'true',
                    'EMPTY_LEG_PAYMENTS_ENABLED' => 'true',
                    'EMPTY_LEG_PAYMENT_RACE_FAKE' => 'true',
                    'EMPTY_LEG_FINANCIAL_ADMIN_USER_IDS' => (string) ($input['financial_admin_user_id'] ?? ''),
                ];
                $workerEnv[getenv('KEVIN_PGSQL_ISOLATED') === '1' ? 'KEVIN_PGSQL_ISOLATED' : 'EMPTY_LEG_CONCURRENCY_ISOLATED'] = '1';
                if (getenv('KEVIN_PGSQL_ISOLATED') !== '1') {
                    $workerEnv['EMPTY_LEG_CONCURRENCY_DATABASE'] = 'empty_legs_8a_concurrency';
                }
                if (($input['remote_succeeded'] ?? false) === true) {
                    $workerEnv['EMPTY_LEG_RACE_INTENT_SUCCEEDED'] = 'true';
                }
                $process->setEnv($workerEnv);
                $process->setInput(json_encode($input + ['name' => $name], JSON_THROW_ON_ERROR));
                $workers[] = $process;
                $process->start();
                $this->awaitLock($name, $process);
            }

            DB::commit();

            return array_map(function (Process $process) {
                $this->assertSame(0, $process->wait(), $process->getErrorOutput());
                try {
                    return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
                } catch (\JsonException $exception) {
                    $this->fail('Worker returned invalid JSON: '.$process->getOutput().' STDERR: '.$process->getErrorOutput());
                }
            }, $workers);
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
            foreach ($workers as $process) {
                if ($process->isRunning()) {
                    $process->stop(1);
                }
            }
        }
    }

    private function heldPaymentBooking(EmptyLeg $leg): array
    {
        $client = $this->client();
        $token = TokenApi::issue($client);
        $response = $this->postJson('/api/v1/client/empty-legs/'.$leg->id.'/bookings', ['quantity' => 2], [
            'Authorization' => 'Bearer '.$token,
            'Idempotency-Key' => 'payment-race-hold-'.Str::uuid(),
        ])->assertCreated();
        $bookingId = (int) $response->json('booking.id');
        $this->fixtureBookingIds[] = $bookingId;
        $this->putJson('/api/v1/client/empty-leg-bookings/'.$bookingId.'/passengers', [
            'passengers' => [['full_name' => 'Prueba Uno'], ['full_name' => 'Prueba Dos']],
        ], ['Authorization' => 'Bearer '.$token])->assertOk();
        $booking = EmptyLegBooking::query()->findOrFail($bookingId);
        $this->acceptSyntheticTerms($booking);

        return [$bookingId, $token];
    }

    private function persistVerifiedContractSignature(EmptyLegBooking $booking, int $clientId): void
    {
        $contract = EmptyLegContract::query()->create([
            'empty_leg_booking_id' => $booking->id,
            'contract_uuid' => (string) Str::uuid(),
            'status' => 'signed',
            'template_version' => 'concurrency-fixture-v1',
            'current_document_version' => 1,
            'signed_at' => now('UTC'),
        ]);
        $snapshot = ['fixture' => 'isolated concurrency test'];
        $pdf = "%PDF-1.7\nSynthetic signed contract for isolated concurrency test\n%%EOF";
        $path = 'testing/empty-leg-concurrency/'.$contract->contract_uuid.'/signed.pdf';
        Storage::disk('charter_private')->put($path, $pdf);
        EmptyLegContractDocument::query()->create([
            'contract_id' => $contract->id,
            'version' => 1,
            'template_version' => 'concurrency-fixture-v1',
            'snapshot' => $snapshot,
            'snapshot_sha256' => hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
            'signature_status' => 'signed',
            'docusign_envelope_id' => 'synthetic-concurrency-envelope-'.$contract->id,
            'signer_user_id' => $clientId,
            'signed_at' => now('UTC'),
            'signed_pdf_private_path' => $path,
            'signed_pdf_sha256' => hash('sha256', $pdf),
        ]);
    }

    private function paymentPayload(int $bookingId, string $token, string $key, string $purpose): array
    {
        return ['payment_booking_id' => $bookingId, 'purpose' => $purpose, 'token' => $token, 'key' => $key];
    }

    private function eventPayload(string $attemptUuid, string $eventId): array
    {
        $attempt = EmptyLegPaymentAttempt::query()->where('uuid', $attemptUuid)->firstOrFail();

        return [
            'leg_id' => $attempt->booking->publication->empty_leg_id,
            'payment_event_attempt_uuid' => $attemptUuid,
            'event_id' => $eventId,
        ];
    }

    private function awaitLock(string $name, Process $process): void
    {
        $deadline = microtime(true) + 8;
        do {
            // pg_stat_activity can cache observations for the parent transaction.
            DB::select('select pg_stat_clear_snapshot()');
            $waiting = DB::selectOne("select pid from pg_stat_activity where application_name = ? and wait_event_type = 'Lock'", [$name]);
            if ($waiting) {
                $this->assertNotNull($waiting->pid);

                return;
            }
            usleep(20000);
        } while ($process->isRunning() && microtime(true) < $deadline);

        $this->fail('A worker did not wait on a PostgreSQL lock. '.$process->getOutput().' '.$process->getErrorOutput());
    }
}
