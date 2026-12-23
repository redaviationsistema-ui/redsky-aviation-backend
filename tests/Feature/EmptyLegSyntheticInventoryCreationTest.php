<?php

namespace Tests\Feature;

use App\Modelos\EmptyLegTestProvider;
use App\Modelos\EmptyLegTestAccount;
use App\Modelos\TokenApi;
use App\Modelos\Usuario;
use App\Servicios\EmptyLegs\EmptyLegService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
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

    private function requestPayload(string $template = 'synthetic-light-jet-v1'): array
    {
        $airports = collect([[19.43, -99.07], [20.53, -103.31]])->map(fn (array $coords) =>
            \App\Modelos\Aeropuerto::query()->create([
                'icao' => strtoupper(Str::random(4)), 'name' => 'Synthetic test airport',
                'latitude' => $coords[0], 'longitude' => $coords[1], 'status' => 'active',
            ]));
        $depart = now('UTC')->addDays(3)->startOfHour();

        return [
            'aircraft_reference' => $template,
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
        $payload = $this->requestPayload();
        $this->withToken($token)->getJson('/api/v1/operator/empty-legs/test-inventory')
            ->assertOk()->assertJsonPath('test_inventory.provider_authorized_scope', 'test')
            ->assertJsonPath('test_inventory.feature_enabled', true)
            ->assertJsonPath('test_inventory.generator_available', true)
            ->assertJsonPath('test_inventory.references.0.code', 'synthetic-light-jet-v1')
            ->assertJsonPath('test_inventory.references.0.reusable_aircraft', [])
            ->assertJsonPath('test_inventory.financial_environment.stripe_mode', 'test')
            ->assertJsonPath('test_inventory.financial_environment.connectivity_verified', false)
            ->assertJsonMissingPath('test_inventory.financial_environment.secret')
            ->assertJsonMissingPath('test_inventory.financial_environment.publishable_key');
        $initialAircraftCount = $provider->aircraft()->count();
        $initialLegCount = \App\Modelos\EmptyLeg::query()->where('provider_id', $provider->id)->count();
        $headers = ['Idempotency-Key' => 'synthetic-'.Str::uuid()];
        $first = $this->withToken($token)->postJson('/api/v1/operator/empty-legs', $payload, $headers)
            ->assertCreated()->assertJsonPath('financial_scope', 'test')
            ->assertJsonPath('test_inventory.synthetic', true)
            ->assertJsonPath('test_inventory.operationally_approved', false);
        $legId = (int) $first->json('empty_leg.id');
        $aircraftId = (int) $first->json('test_inventory.aircraft_id');
        $this->withToken($token)->postJson('/api/v1/operator/empty-legs', $payload, $headers)
            ->assertCreated()->assertJsonPath('empty_leg.id', $legId);
        self::assertSame($initialAircraftCount + 1, $provider->aircraft()->count());
        self::assertSame($initialLegCount + 1, \App\Modelos\EmptyLeg::query()->where('provider_id', $provider->id)->count());
        $this->assertDatabaseHas('aircraft', [
            'id' => $aircraftId, 'provider_id' => $provider->id, 'is_empty_leg_test' => true,
            'status' => 'inactive', 'approved_at' => null,
        ]);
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
        $payload = $this->requestPayload();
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
        $payload['aircraft_reference'] = 'XA-REAL-REGISTRATION';
        unset($payload['aircraft_id']);
        $this->withToken($token)->postJson('/api/v1/operator/empty-legs', $payload, ['Idempotency-Key' => 'badref-'.Str::uuid()])
            ->assertUnprocessable()->assertJsonValidationErrors('aircraft_reference');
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
        $payload = $this->requestPayload();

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

    public function test_revoked_test_provider_cannot_fall_through_to_live_operator_access(): void
    {
        $provider = $this->provider();
        $admin = Usuario::factory()->create(['role' => 'admin']);
        EmptyLegTestProvider::query()->create([
            'provider_id' => $provider->id, 'authorized_by' => $admin->id, 'active' => false, 'reason' => 'revoked fixture',
        ]);
        $payload = $this->requestPayload();
        $this->withToken(TokenApi::issue($provider->user))
            ->postJson('/api/v1/operator/empty-legs', $payload, ['Idempotency-Key' => 'revoked-'.Str::uuid()])
            ->assertForbidden();
        $this->withToken(TokenApi::issue($provider->user))->getJson('/api/v1/operator/empty-legs/test-inventory')->assertForbidden();
        self::assertSame(0, $provider->aircraft()->count());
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
            ->assertOk()->assertJsonPath('test_inventory.provider_authorized_scope', 'test')
            ->assertJsonPath('test_inventory.feature_enabled', false)
            ->assertJsonPath('test_inventory.generator_available', false)
            ->assertJsonFragment(['empty_leg_test_auto_inventory_disabled']);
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

        $created = $this->withToken(TokenApi::issue($owner->user))
            ->postJson('/api/v1/operator/empty-legs', $this->requestPayload(), ['Idempotency-Key' => 'other-owner-'.Str::uuid()])
            ->assertCreated();
        $otherAircraftId = (int) $created->json('test_inventory.aircraft_id');
        $this->withToken(TokenApi::issue($observer->user))->getJson('/api/v1/operator/empty-legs/test-inventory')
            ->assertOk()->assertJsonMissing(['id' => $otherAircraftId]);
    }

    public function test_live_operator_creation_contract_still_uses_owned_aircraft_id_and_reports_persisted_live_scope(): void
    {
        $provider = $this->provider();
        $payload = $this->requestPayload();
        $aircraft = \App\Modelos\Aeronave::factory()->create([
            'provider_id' => $provider->id, 'status' => 'active', 'approved_at' => now(),
            'capacity' => 8, 'range_km' => 5000,
            'base_airport_id' => $payload['origin_airport_id'],
        ]);
        unset($payload['aircraft_reference']);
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
