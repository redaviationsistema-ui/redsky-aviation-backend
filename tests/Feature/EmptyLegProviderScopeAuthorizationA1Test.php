<?php

namespace Tests\Feature;

use App\Modelos\Aeronave;
use App\Modelos\Aeropuerto;
use App\Modelos\EmptyLegTestProvider;
use App\Modelos\TokenApi;
use App\Modelos\Usuario;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\EmptyLegBookingFixtures;
use Tests\TestCase;

class EmptyLegProviderScopeAuthorizationA1Test extends TestCase
{
    use DatabaseTransactions;
    use EmptyLegBookingFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        if (! Schema::hasTable('empty_leg_test_providers') || ! Schema::hasColumn('aircraft', 'is_empty_leg_test')) {
            $this->markTestSkipped('Prepared A1 PostgreSQL schema lacks the provider TEST isolation tables.');
        }
        config(['empty_legs.test_auto_inventory_enabled' => true]);
    }

    private function authorizeTest(int $providerId, bool $active = true): EmptyLegTestProvider
    {
        $admin = Usuario::factory()->create(['role' => Usuario::ROLE_ADMIN, 'status' => 'active']);

        return EmptyLegTestProvider::query()->create([
            'provider_id' => $providerId, 'authorized_by' => $admin->id,
            'active' => $active, 'reason' => 'A1 scope matrix authorization',
        ]);
    }

    private function airports(): array
    {
        return collect([[19.43, -99.07], [20.53, -103.31]])->map(fn (array $point) => Aeropuerto::query()->create([
            'icao' => strtoupper(Str::random(4)), 'name' => 'Provider scope fixture airport',
            'latitude' => $point[0], 'longitude' => $point[1], 'status' => 'active',
        ]))->all();
    }

    public function test_pending_test_only_provider_gets_test_capability_without_commercial_fleet_access(): void
    {
        $provider = \App\Modelos\Proveedor::factory()->create(['approval_status' => 'pending', 'status' => 'pending']);
        $sourceAircraft = Aeronave::factory()->create([
            'provider_id' => $provider->id, 'is_empty_leg_test' => false,
            'manufacturer' => 'Test-only reference maker', 'model' => 'Reference aircraft',
        ]);
        $this->authorizeTest((int) $provider->id);
        $token = TokenApi::issue($provider->user);

        $this->withToken($token)->getJson('/api/v1/operator/empty-legs/provider-capabilities')
            ->assertOk()->assertJsonPath('provider_capabilities.allowed_scopes', ['test'])
            ->assertJsonPath('provider_capabilities.commercial.approved', false)
            ->assertJsonPath('provider_capabilities.test.authorized', true);
        $this->withToken($token)->getJson('/api/v1/operator/aircraft')->assertForbidden();
        $this->withToken($token)->getJson('/api/v1/operator/empty-legs/test-inventory')
            ->assertOk()->assertJsonPath('test_inventory.provider_authorized_scope', 'test')
            ->assertJsonPath('test_inventory.provider_authorized_scopes', ['test'])
            ->assertJsonPath('test_inventory.source_aircraft.0.id', $sourceAircraft->id);
    }

    public function test_commercial_provider_without_test_and_provider_without_any_scope_are_reported_independently(): void
    {
        $live = $this->provider();
        $liveToken = TokenApi::issue($live->user);
        $this->withToken($liveToken)->getJson('/api/v1/operator/empty-legs/provider-capabilities')
            ->assertOk()->assertJsonPath('provider_capabilities.allowed_scopes', ['live'])
            ->assertJsonPath('provider_capabilities.test.authorized', false);
        $this->withToken($liveToken)->getJson('/api/v1/operator/empty-legs/test-inventory')->assertForbidden();

        $none = \App\Modelos\Proveedor::factory()->create(['approval_status' => 'pending', 'status' => 'pending']);
        $noneToken = TokenApi::issue($none->user);
        $this->withToken($noneToken)->getJson('/api/v1/operator/empty-legs/provider-capabilities')
            ->assertOk()->assertJsonPath('provider_capabilities.allowed_scopes', [])
            ->assertJsonPath('provider_capabilities.unavailable_reasons.live.0', 'provider_commercial_approval_required')
            ->assertJsonPath('provider_capabilities.unavailable_reasons.test.0', 'empty_leg_test_provider_not_authorized');
        $this->withToken($noneToken)->getJson('/api/v1/operator/empty-legs')->assertForbidden();
    }

    public function test_dual_provider_keeps_live_fleet_and_publications_separate_from_idempotent_test_inventory(): void
    {
        $provider = $this->provider();
        $liveAircraft = Aeronave::factory()->create([
            'provider_id' => $provider->id, 'is_empty_leg_test' => false,
            'status' => 'active', 'approved_at' => now(), 'capacity' => 8, 'range_km' => 5000,
        ]);
        $authorization = $this->authorizeTest((int) $provider->id);
        $token = TokenApi::issue($provider->user);
        $this->withToken($token)->getJson('/api/v1/operator/empty-legs/provider-capabilities')
            ->assertOk()->assertJsonPath('provider_capabilities.allowed_scopes', ['live', 'test'])
            ->assertJsonPath('provider_capabilities.scope_selection_required', true);
        $this->withToken($token)->getJson('/api/v1/operator/empty-legs/test-inventory')
            ->assertOk()->assertJsonPath('test_inventory.provider_authorized_scope', 'both')
            ->assertJsonPath('test_inventory.provider_authorized_scopes', ['live', 'test'])
            ->assertJsonPath('test_inventory.source_aircraft.0.id', $liveAircraft->id);

        $this->withToken($token)->getJson('/api/v1/operator/aircraft')
            ->assertOk()->assertJsonPath('aircraft.0.id', $liveAircraft->id);

        [$origin, $destination] = $this->airports();
        $departure = now('UTC')->addDays(4)->startOfHour();
        $shared = [
            'origin_airport_id' => $origin->id, 'destination_airport_id' => $destination->id,
            'departure_at' => $departure->toISOString(), 'arrival_at' => $departure->addHours(2)->toISOString(),
            'booking_deadline_at' => $departure->subHours(4)->toISOString(), 'offered_seats' => 4,
            'price_per_seat_minor' => 245000, 'currency' => 'MXN', 'deposit_percent' => 50,
        ];
        $testPayload = ['aircraft_reference_id' => (int) $liveAircraft->id, ...$shared];
        $testKey = 'dual-test-'.Str::uuid();
        $test = $this->withToken($token)->postJson('/api/v1/operator/empty-legs', $testPayload, ['Idempotency-Key' => $testKey])
            ->assertCreated()->assertJsonPath('financial_scope', 'test');
        $testId = (int) $test->json('empty_leg.id');
        $testAircraftId = (int) $test->json('test_inventory.aircraft_id');
        $this->withToken($token)->postJson('/api/v1/operator/empty-legs', $testPayload, ['Idempotency-Key' => $testKey])
            ->assertCreated()->assertJsonPath('empty_leg.id', $testId);

        $livePayload = ['aircraft_id' => $liveAircraft->id, ...$shared];
        $live = $this->withToken($token)->postJson('/api/v1/operator/empty-legs', $livePayload)
            ->assertCreated()->assertJsonPath('empty_leg.is_test', false)->assertJsonPath('financial_scope', 'live');
        $liveId = (int) $live->json('empty_leg.id');

        $this->assertDatabaseHas('aircraft', ['id' => $liveAircraft->id, 'is_empty_leg_test' => false]);
        $this->assertDatabaseHas('aircraft', ['id' => $testAircraftId, 'is_empty_leg_test' => true, 'approved_at' => null]);
        $this->withToken($token)->getJson('/api/v1/operator/empty-legs?scope=live')
            ->assertOk()->assertJsonPath('empty_legs.data.0.id', $liveId);
        $this->withToken($token)->getJson('/api/v1/operator/empty-legs?scope=test')
            ->assertOk()->assertJsonPath('empty_legs.data.0.id', $testId);

        $authorization->forceFill(['active' => false, 'reason' => 'A1 revocation matrix'])->save();
        $this->withToken($token)->getJson('/api/v1/operator/empty-legs/provider-capabilities')
            ->assertOk()->assertJsonPath('provider_capabilities.allowed_scopes', ['live'])
            ->assertJsonPath('provider_capabilities.test.authorization_revoked', true);
        $this->withToken($token)->getJson('/api/v1/operator/empty-legs?scope=live')
            ->assertOk()->assertJsonPath('empty_legs.data.0.id', $liveId);
        $this->withToken($token)->getJson('/api/v1/operator/empty-legs?scope=test')->assertForbidden();
        $this->assertDatabaseHas('empty_legs', ['id' => $liveId, 'is_test' => false]);
        $this->assertDatabaseHas('empty_legs', ['id' => $testId, 'is_test' => true]);
    }
}
