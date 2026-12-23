<?php

namespace Tests\Feature;

use App\Modelos\EmptyLegTestProvider;
use App\Modelos\EmptyLegTestAccount;
use App\Modelos\TokenApi;
use App\Modelos\Usuario;
use App\Servicios\Administracion\FinancialEnvironmentService;
use App\Servicios\EmptyLegs\EmptyLegTestAuthorization;
use App\Servicios\EmptyLegs\EmptyLegService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\EmptyLegBookingFixtures;
use Tests\TestCase;

class EmptyLegSyntheticInventoryCreationTest extends TestCase
{
    use DatabaseTransactions;
    use EmptyLegBookingFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        if (! Schema::hasTable('empty_leg_test_providers') || ! Schema::hasColumn('aircraft', 'is_empty_leg_test')) {
            $this->markTestSkipped('Prepared PostgreSQL schema lacks Empty Leg TEST isolation tables.');
        }
        config(['empty_legs.test_auto_inventory_enabled' => true]);
    }

    private function requestPayload(int $sourceAircraftId): array
    {
        $airports = collect([[19.43, -99.07], [20.53, -103.31]])->map(fn (array $coords) =>
            \App\Modelos\Aeropuerto::query()->create([
                'icao' => strtoupper(Str::random(4)), 'name' => 'Synthetic test airport',
                'latitude' => $coords[0], 'longitude' => $coords[1], 'status' => 'active',
            ]));
        $depart = now('UTC')->addDays(3)->startOfHour();

        return [
            'aircraft_reference_id' => $sourceAircraftId,
            'origin_airport_id' => $airports[0]->id,
            'destination_airport_id' => $airports[1]->id,
            'departure_at' => $depart->toISOString(),
            'arrival_at' => $depart->addHours(2)->toISOString(),
            'booking_deadline_at' => $depart->subHours(4)->toISOString(),
            'offered_seats' => 4,
            'price_per_seat_minor' => 245000,
            'currency' => 'MXN',
            'deposit_percent' => 50,
        ];
    }

    public function test_authorized_provider_creates_synthetic_test_inventory_idempotently_and_live_provider_flow_is_unchanged(): void
    {
        $provider = $this->provider();
        $actor = $provider->user;
        $admin = Usuario::factory()->create(['role' => 'admin']);
        EmptyLegTestProvider::query()->create([
            'provider_id' => $provider->id, 'authorized_by' => $admin->id, 'active' => true, 'reason' => 'isolated test fixture',
        ]);
        $token = TokenApi::issue($actor);
        $route = $this->requestPayload(1);
        $source = \App\Modelos\Aeronave::factory()->create([
            'provider_id' => $provider->id, 'manufacturer' => 'Gulfstream', 'model' => 'G280',
            'category' => 'Midsize Jet', 'capacity' => 8, 'range_km' => 5000, 'speed_kmh' => 850,
            'base_airport_id' => $route['origin_airport_id'], 'is_empty_leg_test' => false,
        ]);
        $source->images()->create(['kind' => 'gallery', 'title' => 'Visible test image', 'image_url' => 'https://example.test/visible.jpg', 'is_main' => true, 'visible_to_client' => true]);
        $source->images()->create(['kind' => 'document', 'title' => 'Private image', 'image_url' => 'https://example.test/private.jpg', 'is_main' => false, 'visible_to_client' => false]);
        $payload = [...$route, 'aircraft_reference_id' => $source->id];
        $this->withToken($token)->getJson('/api/v1/operator/empty-legs/test-inventory')
            ->assertOk()->assertJsonPath('test_inventory.provider_authorized_scope', 'both')
            ->assertJsonPath('test_inventory.feature_enabled', true)
            ->assertJsonPath('test_inventory.generator_available', true)
            ->assertJsonPath('test_inventory.provider_id', $provider->id)
            ->assertJsonPath('test_inventory.source_aircraft.0.id', $source->id)
            ->assertJsonPath('test_inventory.source_aircraft.0.manufacturer', 'Gulfstream')
            ->assertJsonPath('test_inventory.source_aircraft.0.model', 'G280')
            ->assertJsonPath('test_inventory.source_aircraft.0.capacity', 8)
            ->assertJsonPath('test_inventory.source_aircraft.0.images.0.title', 'Visible test image')
            ->assertJsonMissing(['title' => 'Private image'])
            ->assertJsonPath('test_inventory.financial_environment.stripe_mode', 'test')
            ->assertJsonPath('test_inventory.financial_environment.connectivity_verified', false)
            ->assertJsonPath('test_inventory.financial_environment.product_configuration.product', 'empty_legs')
            ->assertJsonMissing(['charter_test_payments_disabled'])
            ->assertJsonMissingPath('test_inventory.financial_environment.secret')
            ->assertJsonMissingPath('test_inventory.financial_environment.publishable_key');
        $initialAircraftCount = $provider->aircraft()->count();
        $availabilitySnapshot = [
            'aircraft_availability' => DB::table('aircraft_availability')->count(),
            'aircraft_availability_blocks' => DB::table('aircraft_availability_blocks')->count(),
        ];
        $initialLegCount = \App\Modelos\EmptyLeg::query()->where('provider_id', $provider->id)->count();
        $headers = ['Idempotency-Key' => 'synthetic-'.Str::uuid()];
        $first = $this->withToken($token)->postJson('/api/v1/operator/empty-legs', $payload, $headers)
            ->assertCreated()->assertJsonPath('financial_scope', 'test')
            ->assertJsonPath('test_inventory.synthetic', true)
            ->assertJsonPath('test_inventory.source_aircraft_id', $source->id)
            ->assertJsonPath('test_inventory.operationally_approved', false);
        $legId = (int) $first->json('empty_leg.id');
        $aircraftId = (int) $first->json('test_inventory.aircraft_id');
        $this->withToken($token)->postJson('/api/v1/operator/empty-legs', $payload, $headers)
            ->assertCreated()->assertJsonPath('empty_leg.id', $legId);
        self::assertSame($initialAircraftCount + 1, $provider->aircraft()->count());
        self::assertSame($availabilitySnapshot, [
            'aircraft_availability' => DB::table('aircraft_availability')->count(),
            'aircraft_availability_blocks' => DB::table('aircraft_availability_blocks')->count(),
        ]);
        self::assertSame($initialLegCount + 1, \App\Modelos\EmptyLeg::query()->where('provider_id', $provider->id)->count());
        $this->assertDatabaseHas('aircraft', [
            'id' => $aircraftId, 'provider_id' => $provider->id, 'is_empty_leg_test' => true,
            'status' => 'inactive', 'approved_at' => null, 'test_source_aircraft_id' => $source->id,
            'manufacturer' => 'Gulfstream', 'model' => 'G280', 'category' => 'Midsize Jet', 'capacity' => 8,
        ]);
        $this->assertDatabaseHas('aircraft', ['id' => $source->id, 'provider_id' => $provider->id, 'is_empty_leg_test' => false, 'model' => 'G280']);
        self::assertSame(1, $provider->aircraft()->findOrFail($aircraftId)->images()->count());
        $this->assertDatabaseHas('empty_legs', ['id' => $legId, 'provider_id' => $provider->id, 'is_test' => true]);
        $this->assertDatabaseHas('empty_leg_publications', ['empty_leg_id' => $legId, 'is_test' => true, 'status' => 'draft']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'empty_leg.test_inventory_generated', 'entity_id' => (string) $legId]);
        $this->withToken($token)->getJson('/api/v1/operator/empty-legs/test-inventory')
            ->assertOk()->assertJsonFragment(['id' => $aircraftId]);
        $this->withToken($token)->getJson('/api/v1/operator/empty-legs')
            ->assertOk()->assertJsonPath('empty_legs.data.0.is_test', true)
            ->assertJsonPath('empty_legs.data.0.financial_scope', 'test');
        $this->withToken($token)->getJson('/api/v1/operator/empty-legs/'.$legId)
            ->assertOk()->assertJsonPath('empty_leg.is_test', true)
            ->assertJsonPath('empty_leg.financial_scope', 'test');

        $liveProvider = $this->provider();
        $liveAircraftCount = $liveProvider->aircraft()->count();
        $live = $this->legForLiveProvider($liveProvider->id);
        self::assertSame($liveAircraftCount + 1, $liveProvider->aircraft()->count());
        self::assertFalse((bool) $live->is_test);
        self::assertFalse((bool) $live->aircraft->is_empty_leg_test);
    }

    public function test_unapproved_provider_cannot_generate_test_inventory_and_bad_reference_is_rejected_without_mutation(): void
    {
        $provider = $this->provider();
        $token = TokenApi::issue($provider->user);
        $payload = $this->requestPayload(1);
        $source = \App\Modelos\Aeronave::factory()->create(['provider_id' => $provider->id, 'is_empty_leg_test' => false]);
        $payload['aircraft_reference_id'] = $source->id;
        $initialAircraftCount = \App\Modelos\Aeronave::query()->count();
        $initialLegCount = \App\Modelos\EmptyLeg::query()->count();
        $this->withToken($token)->postJson('/api/v1/operator/empty-legs', $payload, ['Idempotency-Key' => 'unauthorized-'.Str::uuid()])
            ->assertForbidden();
        self::assertSame($initialAircraftCount, \App\Modelos\Aeronave::query()->count());
        self::assertSame($initialLegCount, \App\Modelos\EmptyLeg::query()->count());

        $admin = Usuario::factory()->create(['role' => 'admin']);
        EmptyLegTestProvider::query()->create([
            'provider_id' => $provider->id, 'authorized_by' => $admin->id, 'active' => true, 'reason' => 'isolated test fixture',
        ]);
        $payload['aircraft_reference_id'] = 'not-an-integer';
        $this->withToken($token)->postJson('/api/v1/operator/empty-legs', $payload, ['Idempotency-Key' => 'badref-'.Str::uuid()])
            ->assertUnprocessable()->assertJsonValidationErrors('aircraft_reference_id');
        self::assertSame($initialAircraftCount, \App\Modelos\Aeronave::query()->count());
        self::assertSame($initialLegCount, \App\Modelos\EmptyLeg::query()->count());
    }

    public function test_generated_publication_is_visible_only_to_test_clients_and_failed_creation_rolls_back(): void
    {
        $provider = $this->provider();
        $admin = Usuario::factory()->create(['role' => 'admin']);
        EmptyLegTestProvider::query()->create([
            'provider_id' => $provider->id, 'authorized_by' => $admin->id, 'active' => true, 'reason' => 'isolated test fixture',
        ]);
        $token = TokenApi::issue($provider->user);
        $payload = $this->requestPayload(1);
        $source = \App\Modelos\Aeronave::factory()->create([
            'provider_id' => $provider->id, 'is_empty_leg_test' => false, 'capacity' => 8,
            'range_km' => 5000, 'speed_kmh' => 850, 'base_airport_id' => $payload['origin_airport_id'],
        ]);
        $payload['aircraft_reference_id'] = (int) $source->id;

        $badPayload = $payload;
        $badPayload['destination_airport_id'] = 999999999;
        $initialAircraftCount = \App\Modelos\Aeronave::query()->count();
        $initialLegCount = \App\Modelos\EmptyLeg::query()->count();
        $this->withToken($token)->postJson('/api/v1/operator/empty-legs', $badPayload, ['Idempotency-Key' => 'rollback-'.Str::uuid()])
            ->assertUnprocessable();
        self::assertSame($initialAircraftCount, \App\Modelos\Aeronave::query()->count());
        self::assertSame($initialLegCount, \App\Modelos\EmptyLeg::query()->count());

        $created = $this->withToken($token)->postJson('/api/v1/operator/empty-legs', $payload, ['Idempotency-Key' => 'visible-'.Str::uuid()])
            ->assertCreated();
        $legId = (int) $created->json('empty_leg.id');
        app(EmptyLegService::class)->transition((int) $provider->id, $legId, \App\Enumeraciones\EmptyLegPublicationStatus::Published, null);

        $testClient = $this->client();
        EmptyLegTestAccount::query()->create([
            'user_id' => $testClient->id, 'authorized_by' => $admin->id, 'active' => true, 'reason' => 'isolated test fixture',
        ]);
        $liveClient = $this->client();
        $this->withToken(TokenApi::issue($testClient))->getJson('/api/v1/client/empty-legs')
            ->assertOk()->assertJsonFragment(['id' => $legId]);
        $this->withToken(TokenApi::issue($liveClient))->getJson('/api/v1/client/empty-legs')
            ->assertOk()->assertJsonMissing(['id' => $legId]);
    }

    public function test_test_generator_rejects_source_aircraft_owned_by_another_provider_without_mutation(): void
    {
        $provider = $this->provider();
        $foreignProvider = $this->provider();
        $admin = Usuario::factory()->create(['role' => 'admin']);
        EmptyLegTestProvider::query()->create([
            'provider_id' => $provider->id, 'authorized_by' => $admin->id, 'active' => true, 'reason' => 'owner isolation test',
        ]);
        $foreignAircraft = \App\Modelos\Aeronave::factory()->create([
            'provider_id' => $foreignProvider->id, 'is_empty_leg_test' => false,
        ]);
        $payload = $this->requestPayload((int) $foreignAircraft->id);
        $aircraftCount = \App\Modelos\Aeronave::query()->count();
        $legCount = \App\Modelos\EmptyLeg::query()->count();

        $this->withToken(TokenApi::issue($provider->user))
            ->postJson('/api/v1/operator/empty-legs', $payload, ['Idempotency-Key' => 'foreign-source-'.Str::uuid()])
            ->assertNotFound();

        self::assertSame($aircraftCount, \App\Modelos\Aeronave::query()->count());
        self::assertSame($legCount, \App\Modelos\EmptyLeg::query()->count());
        $this->assertDatabaseHas('aircraft', [
            'id' => $foreignAircraft->id, 'provider_id' => $foreignProvider->id, 'is_empty_leg_test' => false,
        ]);
    }

    public function test_revoked_test_provider_cannot_fall_through_to_live_operator_access(): void
    {
        $provider = $this->provider();
        $admin = Usuario::factory()->create(['role' => 'admin']);
        EmptyLegTestProvider::query()->create([
            'provider_id' => $provider->id, 'authorized_by' => $admin->id, 'active' => false, 'reason' => 'revoked fixture',
        ]);
        $source = \App\Modelos\Aeronave::factory()->create(['provider_id' => $provider->id, 'is_empty_leg_test' => false]);
        $payload = $this->requestPayload((int) $source->id);
        $this->withToken(TokenApi::issue($provider->user))
            ->postJson('/api/v1/operator/empty-legs', $payload, ['Idempotency-Key' => 'revoked-'.Str::uuid()])
            ->assertForbidden();
        $this->withToken(TokenApi::issue($provider->user))->getJson('/api/v1/operator/empty-legs/test-inventory')->assertForbidden();
        self::assertSame(1, $provider->aircraft()->where('is_empty_leg_test', false)->count());
        self::assertSame(0, $provider->aircraft()->where('is_empty_leg_test', true)->count());
    }

    public function test_test_inventory_read_contract_reports_disabled_flag_and_rejects_unauthorized_provider(): void
    {
        $provider = $this->provider();
        $token = TokenApi::issue($provider->user);
        config(['empty_legs.test_auto_inventory_enabled' => false]);
        $this->withToken($token)->getJson('/api/v1/operator/empty-legs/test-inventory')->assertForbidden();

        $admin = Usuario::factory()->create(['role' => 'admin']);
        EmptyLegTestProvider::query()->create([
            'provider_id' => $provider->id, 'authorized_by' => $admin->id, 'active' => true, 'reason' => 'read-contract fixture',
        ]);
        $this->withToken($token)->getJson('/api/v1/operator/empty-legs/test-inventory')
            ->assertOk()->assertJsonPath('test_inventory.provider_authorized_scope', 'both')
            ->assertJsonPath('test_inventory.feature_enabled', false)
            ->assertJsonPath('test_inventory.generator_available', false)
            ->assertJsonFragment(['empty_leg_test_auto_inventory_disabled']);
    }

    public function test_owned_aircraft_remain_visible_when_traceability_schema_generator_and_financial_status_are_unavailable(): void
    {
        $provider = $this->provider();
        $admin = Usuario::factory()->create(['role' => 'admin']);
        EmptyLegTestProvider::query()->create([
            'provider_id' => $provider->id, 'authorized_by' => $admin->id, 'active' => true, 'reason' => 'independent fleet read',
        ]);
        $source = \App\Modelos\Aeronave::factory()->create([
            'provider_id' => $provider->id, 'is_empty_leg_test' => false,
            'manufacturer' => 'Gulfstream', 'model' => 'G280', 'registration' => 'XA-TRACE',
        ]);
        config(['empty_legs.test_auto_inventory_enabled' => false]);
        $authorization = \Mockery::mock(EmptyLegTestAuthorization::class)->makePartial();
        $authorization->shouldReceive('traceabilitySchemaReady')->andReturn(false);
        $this->app->instance(EmptyLegTestAuthorization::class, $authorization);
        $financial = \Mockery::mock(FinancialEnvironmentService::class);
        $financial->shouldReceive('status')->andThrow(new \RuntimeException('financial check unavailable'));
        $this->app->instance(FinancialEnvironmentService::class, $financial);

        $this->withToken(TokenApi::issue($provider->user))->getJson('/api/v1/operator/empty-legs/test-inventory')
            ->assertOk()
            ->assertJsonPath('test_inventory.source_aircraft_status', 'available')
            ->assertJsonPath('test_inventory.source_aircraft_count', 1)
            ->assertJsonPath('test_inventory.source_aircraft.0.id', $source->id)
            ->assertJsonPath('test_inventory.source_aircraft.0.registration', 'XA-TRACE')
            ->assertJsonPath('test_inventory.traceability_schema_available', false)
            ->assertJsonPath('test_inventory.generator_available', false)
            ->assertJsonFragment(['empty_leg_test_schema_unavailable'])
            ->assertJsonPath('test_inventory.financial_environment.status', 'unavailable')
            ->assertJsonFragment(['empty_legs_financial_status_unavailable']);
        $this->assertDatabaseHas('aircraft', [
            'id' => $source->id, 'provider_id' => $provider->id,
            'is_empty_leg_test' => false, 'registration' => 'XA-TRACE',
        ]);
    }

    public function test_owned_aircraft_read_is_independent_of_disabled_test_and_live_payment_switches(): void
    {
        $provider = $this->provider();
        $admin = Usuario::factory()->create(['role' => 'admin']);
        EmptyLegTestProvider::query()->create([
            'provider_id' => $provider->id, 'authorized_by' => $admin->id, 'active' => true, 'reason' => 'payment isolation read',
        ]);
        $source = \App\Modelos\Aeronave::factory()->create([
            'provider_id' => $provider->id, 'is_empty_leg_test' => false,
        ]);
        config([
            'empty_legs.payments_enabled' => false,
            'empty_legs.test_payments_enabled' => false,
            'empty_legs.live_payments_enabled' => false,
        ]);

        $this->withToken(TokenApi::issue($provider->user))->getJson('/api/v1/operator/empty-legs/test-inventory')
            ->assertOk()
            ->assertJsonPath('test_inventory.source_aircraft_status', 'available')
            ->assertJsonPath('test_inventory.source_aircraft.0.id', $source->id)
            ->assertJsonPath('test_inventory.financial_environment.product_configuration.payments_enabled', false)
            ->assertJsonPath('test_inventory.financial_environment.product_configuration.mode_payments_enabled', false);
    }

    public function test_test_inventory_read_contract_never_lists_another_providers_synthetic_aircraft(): void
    {
        $admin = Usuario::factory()->create(['role' => 'admin']);
        $owner = $this->provider();
        $observer = $this->provider();
        foreach ([$owner, $observer] as $provider) {
            EmptyLegTestProvider::query()->create([
                'provider_id' => $provider->id, 'authorized_by' => $admin->id, 'active' => true, 'reason' => 'read-contract fixture',
            ]);
        }

        $ownerSource = \App\Modelos\Aeronave::factory()->create(['provider_id' => $owner->id, 'is_empty_leg_test' => false]);
        $observerSource = \App\Modelos\Aeronave::factory()->create(['provider_id' => $observer->id, 'is_empty_leg_test' => false]);
        $created = $this->withToken(TokenApi::issue($owner->user))
            ->postJson('/api/v1/operator/empty-legs', $this->requestPayload((int) $ownerSource->id), ['Idempotency-Key' => 'other-owner-'.Str::uuid()])
            ->assertCreated();
        $otherAircraftId = (int) $created->json('test_inventory.aircraft_id');
        $this->withToken(TokenApi::issue($observer->user))->getJson('/api/v1/operator/empty-legs/test-inventory')
            ->assertOk()->assertJsonPath('test_inventory.source_aircraft.0.id', $observerSource->id)
            ->assertJsonMissing(['id' => $otherAircraftId]);
    }

    public function test_live_operator_creation_contract_still_uses_owned_aircraft_id_and_reports_persisted_live_scope(): void
    {
        $provider = $this->provider();
        $payload = $this->requestPayload(1);
        $aircraft = \App\Modelos\Aeronave::factory()->create([
            'provider_id' => $provider->id, 'status' => 'active', 'approved_at' => now(),
            'capacity' => 8, 'range_km' => 5000,
            'base_airport_id' => $payload['origin_airport_id'],
        ]);
        unset($payload['aircraft_reference_id']);
        $payload['aircraft_id'] = $aircraft->id;

        $created = $this->withToken(TokenApi::issue($provider->user))
            ->postJson('/api/v1/operator/empty-legs', $payload)
            ->assertCreated()->assertJsonPath('empty_leg.is_test', false)
            ->assertJsonPath('empty_leg.financial_scope', 'live')
            ->assertJsonPath('empty_leg.aircraft.id', $aircraft->id);
        $legId = (int) $created->json('empty_leg.id');
        $this->withToken(TokenApi::issue($provider->user))->getJson('/api/v1/operator/empty-legs')
            ->assertOk()->assertJsonPath('empty_legs.data.0.is_test', false)
            ->assertJsonPath('empty_legs.data.0.financial_scope', 'live');
        $this->withToken(TokenApi::issue($provider->user))->getJson('/api/v1/operator/empty-legs/'.$legId)
            ->assertOk()->assertJsonPath('empty_leg.is_test', false)
            ->assertJsonPath('empty_leg.financial_scope', 'live');
    }

    private function legForLiveProvider(int $providerId): \App\Modelos\EmptyLeg
    {
        $live = app(EmptyLegService::class);
        $provider = \App\Modelos\Proveedor::query()->findOrFail($providerId);
        $aircraft = \App\Modelos\Aeronave::factory()->create([
            'provider_id' => $providerId, 'status' => 'active', 'approved_at' => now(), 'capacity' => 6, 'range_km' => 4000,
        ]);
        $airports = collect([[19.43, -99.07], [20.53, -103.31]])->map(fn (array $coords) => \App\Modelos\Aeropuerto::query()->create([
            'icao' => strtoupper(Str::random(4)), 'name' => 'Live fixture airport', 'latitude' => $coords[0], 'longitude' => $coords[1], 'status' => 'active',
        ]));
        $depart = now('UTC')->addDays(4)->startOfHour();
        return $live->save($providerId, null, [
            'aircraft_id' => $aircraft->id, 'origin_airport_id' => $airports[0]->id, 'destination_airport_id' => $airports[1]->id,
            'departure_at' => $depart->toISOString(), 'arrival_at' => $depart->addHours(2)->toISOString(),
            'booking_deadline_at' => $depart->subHours(4)->toISOString(), 'offered_seats' => 4,
            'price_per_seat_minor' => 245000, 'currency' => 'MXN', 'deposit_percent' => 50,
        ]);
    }
}
