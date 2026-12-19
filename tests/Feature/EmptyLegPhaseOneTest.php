<?php

namespace Tests\Feature;

use App\Modelos\Aeronave;
use App\Modelos\Aeropuerto;
use App\Modelos\AircraftAvailabilityBlock;
use App\Modelos\Proveedor;
use App\Modelos\TokenApi;
use App\Modelos\Usuario;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EmptyLegPhaseOneTest extends TestCase
{
    use RefreshDatabase;

    private const OPERATOR = '/api/v1/operator/empty-legs';

    private const CLIENT = '/api/v1/client/empty-legs';

    private const ADMIN = '/api/v1/admin/empty-legs';

    public function test_provider_can_publish_pause_edit_resume_and_cancel(): void
    {
        [$provider, $aircraft, $payload] = $this->scenario();
        $this->login($provider->user);
        $created = $this->postJson(self::OPERATOR, $payload)->assertCreated()
            ->assertJsonPath('empty_leg.publication.status', 'draft')
            ->assertJsonPath('empty_leg.publication.deposit_percent', 50)
            ->assertJsonPath('empty_leg.departure_at', '2035-06-10T16:00:00.000000Z');
        $id = $created->json('empty_leg.id');
        $this->assertSame('2035-06-10T16:00:00.000000Z', CarbonImmutable::parse(
            DB::table('empty_legs')->where('id', $id)->value('departure_at')
        )->toISOString());

        $url = self::OPERATOR.'/'.$id;
        $this->getJson(self::OPERATOR)->assertOk()->assertJsonCount(1, 'empty_legs.data');
        $this->getJson($url)->assertOk()->assertJsonPath('empty_leg.aircraft.id', $aircraft->id);
        $this->postJson($url.'/publish')->assertOk()->assertJsonPath('empty_leg.publication.status', 'published');
        $this->postJson($url.'/publish')->assertOk();
        $this->patchJson($url, ['offered_seats' => 4])->assertConflict();
        $this->postJson($url.'/pause')->assertOk()->assertJsonPath('empty_leg.publication.status', 'paused');
        $this->patchJson($url, ['offered_seats' => 4, 'deposit_percent' => 65])->assertOk()
            ->assertJsonPath('empty_leg.publication.deposit_percent', 65);
        $this->postJson($url.'/publish')->assertOk();
        $this->postJson($url.'/cancel', ['reason' => 'Cambio operativo.'])->assertOk()
            ->assertJsonPath('empty_leg.publication.status', 'cancelled')
            ->assertJsonPath('empty_leg.publication.cancellation_reason', 'Cambio operativo.');
        $this->postJson($url.'/publish')->assertConflict();
        $this->assertDatabaseCount('aircraft_availability_blocks', 0);
        $this->assertDatabaseCount('reservations', 0);
    }

    public function test_provider_isolation_and_read_only_admin_supervision(): void
    {
        [$provider, , $payload] = $this->scenario();
        $other = $this->provider();
        $this->postJson(self::OPERATOR, $payload)->assertUnauthorized();
        $this->login($provider->user);
        $id = $this->postJson(self::OPERATOR, $payload)->assertCreated()->json('empty_leg.id');

        $this->login($other->user);
        $url = self::OPERATOR.'/'.$id;
        $this->postJson(self::OPERATOR, $payload)->assertNotFound();
        $this->getJson(self::OPERATOR)->assertOk()->assertJsonCount(0, 'empty_legs.data');
        $this->getJson($url)->assertNotFound();
        $this->patchJson($url, ['offered_seats' => 1])->assertNotFound();
        $this->postJson($url.'/publish')->assertNotFound();
        $this->getJson(self::ADMIN)->assertForbidden();

        $this->login(Usuario::factory()->create(['role' => 'admin']));
        $this->getJson(self::ADMIN)->assertOk()->assertJsonCount(1, 'empty_legs.data');
        $this->getJson(self::ADMIN.'/'.$id)->assertOk()->assertJsonPath('empty_leg.provider_id', $provider->id);
        $this->postJson($url.'/publish')->assertForbidden();

        $provider->update(['admin_validation_status' => 'pending_review']);
        $this->login($provider->user);
        $this->postJson($url.'/publish')->assertForbidden();
    }

    public function test_client_catalog_rechecks_deadline_eligibility_and_charter_availability(): void
    {
        [$provider, $aircraft, $payload] = $this->scenario();
        $this->login($provider->user);
        $id = $this->postJson(self::OPERATOR, $payload)->assertCreated()->json('empty_leg.id');
        $url = self::CLIENT.'/'.$id;

        $client = Usuario::factory()->create(['role' => 'client']);
        $this->login($client);
        $this->getJson($url)->assertNotFound();

        $this->login($provider->user);
        $this->postJson(self::OPERATOR.'/'.$id.'/publish')->assertOk();
        $overlap = $this->postJson(self::OPERATOR, $payload)->assertCreated()->json('empty_leg.id');
        $this->postJson(self::OPERATOR.'/'.$overlap.'/publish')->assertConflict();

        $this->login($client);
        $this->getJson(self::CLIENT)->assertOk()->assertJsonCount(1, 'empty_legs');
        $this->getJson($url)->assertOk()->assertJsonMissingPath('empty_leg.provider_id')
            ->assertJsonPath('empty_leg.publication.price_per_seat_minor', 245000);

        $block = AircraftAvailabilityBlock::query()->create([
            'aircraft_id' => $aircraft->id,
            'start_datetime' => '2035-06-10 09:30:00',
            'end_datetime' => '2035-06-10 12:30:00',
            'status' => 'booked',
        ]);
        $this->getJson(self::CLIENT)->assertOk()->assertJsonCount(0, 'empty_legs');
        $this->getJson($url)->assertNotFound();
        $block->update(['status' => 'released']);

        $aircraft->update(['capacity' => 1]);
        $this->getJson($url)->assertNotFound();
        $aircraft->update(['capacity' => 6]);
        $this->getJson($url)->assertOk();

        $this->travelTo(CarbonImmutable::parse('2035-06-10T14:00:00Z'));
        $this->getJson(self::CLIENT)->assertOk()->assertJsonCount(0, 'empty_legs');
        $this->getJson($url)->assertNotFound();
    }

    public function test_client_api_keeps_physical_seats_distinct_when_bookings_are_disabled(): void
    {
        config(['empty_legs.bookings_enabled' => false]);
        $client = Usuario::factory()->create(['role' => 'client']);
        [$provider, , $basePayload] = $this->scenario();
        $this->login($client);

        foreach ([1, 4, 6] as $index => $seats) {
            $departure = CarbonImmutable::parse('2035-06-10T16:00:00Z')->addDays($index * 2);
            $payload = array_replace($basePayload, [
                'departure_at' => $departure->toISOString(),
                'arrival_at' => $departure->addHours(2)->toISOString(),
                'booking_deadline_at' => $departure->subHours(2)->toISOString(),
                'offered_seats' => $seats,
            ]);
            $this->login($provider->user);
            $id = $this->postJson(self::OPERATOR, $payload)->assertCreated()->json('empty_leg.id');
            $this->postJson(self::OPERATOR.'/'.$id.'/publish')->assertOk();

            $this->login($client);
            $this->getJson(self::CLIENT.'/'.$id)->assertOk()
                ->assertJsonPath('empty_leg.publication.offered_seats', $seats)
                ->assertJsonPath('empty_leg.publication.held_seats', 0)
                ->assertJsonPath('empty_leg.publication.confirmed_seats', 0)
                ->assertJsonPath('empty_leg.publication.available_seats', $seats)
                ->assertJsonPath('empty_leg.publication.availability_status', 'bookings_disabled')
                ->assertJsonPath('empty_leg.publication.can_book', false);
        }
    }

    public function test_validates_capacity_canonical_airports_and_dates_and_refuses_blocked_aircraft(): void
    {
        [$provider, $aircraft, $payload] = $this->scenario();
        $this->login($provider->user);
        $this->postJson(self::OPERATOR, array_replace($payload, ['offered_seats' => 7]))
            ->assertUnprocessable()->assertJsonValidationErrors('offered_seats');
        $this->postJson(self::OPERATOR, array_replace($payload, ['departure_at' => '2035-06-10T10:00:00']))
            ->assertUnprocessable()->assertJsonValidationErrors('departure_at');
        $this->postJson(self::OPERATOR, array_replace($payload, ['booking_deadline_at' => $payload['arrival_at']]))
            ->assertUnprocessable()->assertJsonValidationErrors('booking_deadline_at');
        $this->postJson(self::OPERATOR, array_replace($payload, ['destination_airport_id' => $payload['origin_airport_id']]))
            ->assertUnprocessable();
        $this->postJson(self::OPERATOR, $payload + ['provider_id' => $provider->id])
            ->assertUnprocessable()->assertJsonValidationErrors('provider_id');

        $id = $this->postJson(self::OPERATOR, $payload)->assertCreated()->json('empty_leg.id');
        $aircraft->update(['status' => 'maintenance']);
        $this->postJson(self::OPERATOR.'/'.$id.'/publish')->assertConflict();
        $this->assertDatabaseHas('empty_leg_publications', ['empty_leg_id' => $id, 'status' => 'draft']);
    }

    public function test_persists_per_leg_timezones_without_mutating_the_airport_catalog(): void
    {
        [$provider, , $payload] = $this->scenario();
        $this->login($provider->user);

        $this->postJson(self::OPERATOR, array_replace($payload, ['origin_timezone' => 'Mars/Olympus']))
            ->assertUnprocessable()->assertJsonValidationErrors('origin_timezone');

        $payload['origin_timezone'] = 'America/Mexico_City';
        $payload['destination_timezone'] = 'Europe/Madrid';
        $id = $this->postJson(self::OPERATOR, $payload)->assertCreated()
            ->assertJsonPath('empty_leg.origin_timezone', 'America/Mexico_City')
            ->assertJsonPath('empty_leg.destination_timezone', 'Europe/Madrid')
            ->assertJsonPath('empty_leg.origin_airport.timezone', 'America/Mexico_City')
            ->assertJsonPath('empty_leg.origin_airport.catalog_timezone', null)
            ->assertJsonPath('empty_leg.destination_airport.timezone', 'Europe/Madrid')
            ->json('empty_leg.id');

        $this->assertDatabaseHas('empty_legs', [
            'id' => $id,
            'origin_timezone' => 'America/Mexico_City',
            'destination_timezone' => 'Europe/Madrid',
        ]);
        $this->assertDatabaseHas('airports', [
            'id' => $payload['origin_airport_id'],
            'timezone' => null,
        ]);

        $this->patchJson(self::OPERATOR.'/'.$id, ['destination_timezone' => 'Europe/London'])
            ->assertOk()
            ->assertJsonPath('empty_leg.destination_timezone', 'Europe/London')
            ->assertJsonPath('empty_leg.destination_airport.timezone', 'Europe/London');

        $this->getJson(self::OPERATOR.'/'.$id)->assertOk()
            ->assertJsonPath('empty_leg.origin_timezone', 'America/Mexico_City')
            ->assertJsonPath('empty_leg.destination_timezone', 'Europe/London');

        $this->login($provider->user);
        $this->postJson(self::OPERATOR.'/'.$id.'/publish')->assertOk();
        $this->login(Usuario::factory()->create(['role' => 'client']));
        $this->getJson(self::CLIENT.'/'.$id)->assertOk()
            ->assertJsonPath('empty_leg.origin_airport.timezone', 'America/Mexico_City')
            ->assertJsonPath('empty_leg.origin_airport.catalog_timezone', null)
            ->assertJsonPath('empty_leg.destination_airport.timezone', 'Europe/London');
    }

    public function test_catalog_filters_and_paginates_only_eligible_publications(): void
    {
        [$provider, , $payload] = $this->scenario();
        $this->login($provider->user);
        $first = $this->postJson(self::OPERATOR, $payload)->assertCreated()->json('empty_leg.id');
        $this->postJson(self::OPERATOR.'/'.$first.'/publish')->assertOk();
        $this->postJson(self::OPERATOR, $payload)->assertCreated();
        $second = $this->postJson(self::OPERATOR, array_replace($payload, [
            'departure_at' => '2035-06-11T16:00:00Z',
            'arrival_at' => '2035-06-11T18:00:00Z',
            'booking_deadline_at' => '2035-06-11T14:00:00Z',
        ]))->assertCreated()->json('empty_leg.id');
        $this->postJson(self::OPERATOR.'/'.$second.'/publish')->assertOk();

        $this->login(Usuario::factory()->create(['role' => 'client']));
        $this->getJson(self::CLIENT.'?limit=1&origin_airport_id='.$payload['origin_airport_id'])
            ->assertOk()->assertJsonCount(1, 'empty_legs')
            ->assertJsonPath('empty_legs.0.id', $first)->assertJsonPath('next_after_id', $first);
        $this->getJson(self::CLIENT.'?limit=1&after_id='.$first)
            ->assertOk()->assertJsonCount(1, 'empty_legs')
            ->assertJsonPath('empty_legs.0.id', $second)->assertJsonPath('next_after_id', null);
        $this->getJson(self::CLIENT.'?destination_airport_id='.$payload['origin_airport_id'])
            ->assertOk()->assertJsonCount(0, 'empty_legs');
    }

    private function scenario(): array
    {
        $this->travelTo(CarbonImmutable::parse('2035-06-01T12:00:00Z'));
        $provider = $this->provider();
        $origin = Aeropuerto::query()->create([
            'icao' => 'MMMX', 'iata' => 'MEX', 'name' => 'Ciudad de México',
            'latitude' => 19.4361, 'longitude' => -99.0719, 'status' => 'active',
        ]);
        $destination = Aeropuerto::query()->create([
            'icao' => 'MMGL', 'iata' => 'GDL', 'name' => 'Guadalajara',
            'latitude' => 20.5218, 'longitude' => -103.311, 'status' => 'active',
        ]);
        $aircraft = Aeronave::factory()->create([
            'provider_id' => $provider->id, 'capacity' => 6, 'range_km' => 4000,
            'base_airport_id' => $origin->id, 'approved_at' => now(), 'status' => 'active',
        ]);

        return [$provider, $aircraft, [
            'aircraft_id' => $aircraft->id,
            'origin_airport_id' => $origin->id,
            'destination_airport_id' => $destination->id,
            'departure_at' => '2035-06-10T10:00:00-06:00',
            'arrival_at' => '2035-06-10T12:00:00-06:00',
            'booking_deadline_at' => '2035-06-10T08:00:00-06:00',
            'offered_seats' => 3,
            'price_per_seat_minor' => 245000,
            'currency' => 'MXN',
        ]];
    }

    private function provider(): Proveedor
    {
        return Proveedor::factory()->create([
            'status' => 'active', 'operator_status' => 'active',
            'approval_status' => 'approved', 'admin_validation_status' => 'approved',
        ]);
    }

    private function login(Usuario $user): void
    {
        $this->withToken(TokenApi::issue($user));
    }
}
