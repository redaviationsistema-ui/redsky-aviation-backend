<?php

namespace Tests\Feature;

use App\Enumeraciones\EmptyLegPublicationStatus;
use App\Modelos\AircraftAvailabilityBlock;
use App\Modelos\DisponibilidadAeronave;
use App\Modelos\EmptyLeg;
use App\Modelos\TokenApi;
use App\Modelos\Usuario;
use App\Servicios\EmptyLegs\EmptyLegService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\EmptyLegBookingFixtures;
use Tests\TestCase;

class EmptyLegBookingTest extends TestCase
{
    use DatabaseTransactions;
    use EmptyLegBookingFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires a migrated test PostgreSQL database.');
        }
        config(['empty_legs.bookings_enabled' => true]);
    }

    public function test_snapshot_idempotency_passengers_and_access_boundaries(): void
    {
        $leg = $this->published();
        $owner = $this->client();
        $this->withToken(TokenApi::issue($owner));
        $created = $this->hold($leg, 2)->assertCreated()
            ->assertJsonPath('booking.quantity', 2)
            ->assertJsonPath('booking.status', 'held')
            ->assertJsonPath('booking.total_minor', 490000)
            ->assertJsonPath('booking.deposit_minor', 245000)
            ->assertJsonPath('booking.balance_minor', 245000)
            ->assertJsonPath('inventory.available_seats', 1);
        $this->hold($leg, 2)->assertCreated()->assertExactJson($created->json());
        $this->hold($leg, 1)->assertConflict()->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');
        $this->hold($leg, 2, 'overflow')->assertConflict()->assertJsonPath('inventory.available_seats', 1);
        $url = '/api/v1/client/empty-leg-bookings/'.$created->json('booking.id');
        $passengers = ['passengers' => [['full_name' => 'Persona Uno'], ['full_name' => 'Persona Dos']]];
        $this->putJson($url.'/passengers', $passengers)->assertOk()
            ->assertJsonPath('booking.passengers.1.full_name', 'Persona Dos')
            ->assertJsonPath('booking.expires_at', $created->json('booking.expires_at'));
        $this->putJson($url.'/passengers', $passengers)->assertOk()->assertJsonCount(2, 'booking.passengers');
        $this->putJson($url.'/passengers', ['passengers' => [...$passengers['passengers'], ['full_name' => 'Persona Tres']]])
            ->assertUnprocessable();
        $this->assertNotSame('Persona Uno', DB::table('empty_leg_passengers')->where('booking_id', $created->json('booking.id'))->where('position', 1)->value('full_name'));
        $this->getJson('/api/v1/client/empty-leg-bookings')->assertOk()->assertJsonCount(1, 'bookings.data');
        $this->getJson('/api/v1/client/empty-legs/'.$leg->id)->assertOk()
            ->assertJsonPath('empty_leg.publication.offered_seats', 3)
            ->assertJsonPath('empty_leg.publication.held_seats', 2)
            ->assertJsonPath('empty_leg.publication.available_seats', 1);
        $this->getJson('/api/v1/client/empty-legs?origin_airport_id='.$leg->origin_airport_id)->assertOk()
            ->assertJsonPath('empty_legs.0.publication.held_seats', 2);

        $this->withToken(TokenApi::issue($this->client()));
        $this->getJson($url)->assertNotFound();
        $this->postJson($url.'/cancel')->assertNotFound();
        $this->putJson($url.'/passengers', $passengers)->assertNotFound();
        $this->getJson('/api/v1/admin/empty-leg-bookings')->assertForbidden();

        $providerUrl = '/api/v1/operator/empty-leg-bookings/'.$created->json('booking.id');
        $this->withToken(TokenApi::issue($this->provider()->user));
        $this->getJson($providerUrl)->assertNotFound();
        $this->getJson('/api/v1/operator/empty-legs/'.$leg->id.'/bookings')->assertNotFound();
        $this->withToken(TokenApi::issue($leg->provider->user));
        $this->getJson('/api/v1/operator/empty-legs')->assertOk()
            ->assertJsonPath('empty_legs.data.0.publication.offered_seats', 3)
            ->assertJsonPath('empty_legs.data.0.publication.held_seats', 2)
            ->assertJsonPath('empty_legs.data.0.publication.confirmed_seats', 0)
            ->assertJsonPath('empty_legs.data.0.publication.available_seats', 1);
        $this->getJson('/api/v1/operator/empty-legs/'.$leg->id)->assertOk()
            ->assertJsonPath('empty_leg.publication.held_seats', 2)
            ->assertJsonPath('empty_leg.publication.available_seats', 1);
        $this->getJson($providerUrl)->assertOk()->assertJsonCount(0, 'booking.passengers');
        $this->getJson('/api/v1/operator/empty-legs/'.$leg->id.'/bookings')->assertOk()->assertJsonCount(1, 'bookings.data');

        $this->withToken(TokenApi::issue(Usuario::factory()->create(['role' => 'admin'])));
        $this->getJson('/api/v1/admin/empty-legs')->assertOk()
            ->assertJsonPath('empty_legs.data.0.publication.held_seats', 2)
            ->assertJsonPath('empty_legs.data.0.publication.confirmed_seats', 0)
            ->assertJsonPath('empty_legs.data.0.publication.available_seats', 1);
        $this->getJson('/api/v1/admin/empty-legs/'.$leg->id)->assertOk()
            ->assertJsonPath('empty_leg.publication.offered_seats', 3)
            ->assertJsonPath('empty_leg.publication.held_seats', 2)
            ->assertJsonPath('empty_leg.publication.available_seats', 1);
        $date = now('UTC')->toDateString();
        $this->getJson('/api/v1/admin/empty-leg-bookings?'.http_build_query([
            'status' => 'held', 'provider_id' => $leg->provider_id, 'publication_id' => $leg->publication->id,
            'created_from' => $date, 'created_to' => $date,
        ]))->assertOk()->assertJsonPath('bookings.total', 1);
        $this->getJson('/api/v1/admin/empty-leg-bookings/'.$created->json('booking.id'))
            ->assertOk()->assertJsonCount(0, 'booking.passengers');
    }

    public function test_eligibility_state_quantity_and_money_are_validated(): void
    {
        $leg = $this->leg();
        $this->withToken(TokenApi::issue($this->client()));
        $this->hold($leg, 1)->assertConflict();
        $this->postJson('/api/v1/client/empty-legs/999999/bookings', ['quantity' => 1], ['Idempotency-Key' => 'missing'])->assertNotFound();
        $this->hold($leg, 0)->assertUnprocessable();
        $this->postJson('/api/v1/client/empty-legs/'.$leg->id.'/bookings', ['quantity' => 1])->assertUnprocessable();
        $this->postJson('/api/v1/client/empty-legs/'.$leg->id.'/bookings', ['quantity' => 1, 'status' => 'confirmed', 'total_minor' => 1], ['Idempotency-Key' => 'tamper'])->assertUnprocessable();
        $this->transition($leg, EmptyLegPublicationStatus::Published);
        $leg->aircraft->update(['status' => 'maintenance']);
        $this->hold($leg, 1)->assertConflict();
        $leg->aircraft->update(['status' => 'active']);
        $leg->publication->update(['booking_deadline_at' => now('UTC')->subMinute()]);
        $this->hold($leg, 1)->assertConflict();
        $leg->publication->update(['booking_deadline_at' => now('UTC')->addMinutes(2)]);
        $result = $this->hold($leg, 1)->assertCreated();
        $this->assertSame($leg->publication->fresh()->booking_deadline_at->toISOString(), $result->json('booking.expires_at'));
        foreach ([0 => 0, 50 => 51, 100 => 101] as $percent => $deposit) {
            $option = $this->published(3, $percent, 101);
            $this->hold($option, 1, 'deposit-'.$percent)->assertCreated()
                ->assertJsonPath('booking.status', 'held')
                ->assertJsonPath('booking.deposit_minor', $deposit)
                ->assertJsonPath('booking.balance_minor', 101 - $deposit);
        }
    }

    public function test_pause_expiration_and_cancellation_preserve_only_live_protection(): void
    {
        $leg = $this->published();
        $token = TokenApi::issue($this->client());
        $this->withToken($token);
        $first = $this->hold($leg, 2)->assertCreated()->json('booking.id');
        $this->travel(1)->minutes();
        $second = $this->hold($leg, 1, 'second')->assertCreated()->json('booking.id');
        $this->getJson('/api/v1/client/empty-legs/'.$leg->id)->assertOk()
            ->assertJsonPath('empty_leg.publication.available_seats', 0)
            ->assertJsonPath('empty_leg.publication.availability_status', 'sold_out')
            ->assertJsonPath('empty_leg.publication.can_book', false);
        $this->assertSame(1, $leg->protection()->count());
        $this->transition($leg, EmptyLegPublicationStatus::Paused);
        $this->hold($leg, 1, 'paused')->assertConflict();
        $this->assertSame('held', $leg->protection()->firstOrFail()->status);
        $newPrice = ['price_per_seat_minor' => 1];
        $this->withToken(TokenApi::issue($leg->provider->user));
        $operator = '/api/v1/operator/empty-legs/'.$leg->id;
        $this->patchJson($operator, ['offered_seats' => 2])->assertConflict();
        $this->patchJson($operator, ['arrival_at' => now('UTC')->addDays(2)->toISOString()])->assertConflict();
        $this->patchJson($operator, $newPrice)->assertOk();
        $this->withToken($token);
        $path = '/api/v1/client/empty-leg-bookings/';
        $this->getJson($path.$first)->assertOk()->assertJsonPath('booking.unit_price_minor', 245000);
        $this->transition($leg, EmptyLegPublicationStatus::Published);
        $this->travel(14)->minutes();
        $this->getJson($path.$first)->assertOk()->assertJsonPath('booking.status', 'expired');
        $this->putJson($path.$first.'/passengers', ['passengers' => []])->assertConflict();
        $this->getJson('/api/v1/client/empty-legs/'.$leg->id)->assertOk()->assertJsonPath('empty_leg.publication.available_seats', 2);
        $this->hold($leg, 2)->assertCreated()->assertJsonPath('booking.id', $first);
        $this->artisan('skygroup:expire-empty-leg-bookings')->expectsOutputToContain('Apartados expirados:')->assertSuccessful();
        $this->artisan('skygroup:expire-empty-leg-bookings')->expectsOutput('Apartados expirados: 0')->assertSuccessful();
        $this->assertSame('held', $leg->protection()->firstOrFail()->status);
        $this->postJson($path.$second.'/cancel', ['reason' => 'Cambio personal'])->assertOk()->assertJsonPath('booking.status', 'cancelled');
        $this->postJson($path.$second.'/cancel')->assertOk()->assertJsonPath('booking.cancellation_reason', 'Cambio personal');
        $this->assertSame('released', $leg->protection()->firstOrFail()->status);

        $third = $this->hold($leg, 1, 'before-flight-cancel')->assertCreated()->json('booking.id');
        $this->transition($leg, EmptyLegPublicationStatus::Cancelled);
        $this->getJson($path.$third)->assertOk()->assertJsonPath('booking.status', 'cancelled');
        $this->getJson('/api/v1/client/empty-legs/'.$leg->id)->assertNotFound();
        $this->hold($leg, 1, 'cancelled')->assertConflict();
        $this->assertSame('released', $leg->protection()->firstOrFail()->status);
    }

    public function test_charter_and_manual_windows_exist_in_the_same_agenda(): void
    {
        $leg = $this->published();
        $this->withToken(TokenApi::issue($this->client()));
        $start = $leg->departure_at->setTimezone(config('app.timezone'));
        $end = $leg->arrival_at->setTimezone(config('app.timezone'));
        $charter = AircraftAvailabilityBlock::query()->create([
            'aircraft_id' => $leg->aircraft_id,
            'start_datetime' => $start,
            'end_datetime' => $end,
            'status' => 'booked',
        ]);
        $this->hold($leg, 1)->assertConflict();
        $charter->update(['start_datetime' => $end, 'end_datetime' => $end->addHour()]);
        $booking = $this->hold($leg, 1)->assertCreated()->json('booking.id');
        $this->withToken(TokenApi::issue($leg->provider->user));
        $this->postJson('/api/v1/operator/availability', [
            'aircraft_id' => $leg->aircraft_id,
            'start_datetime' => $start->format('Y-m-d H:i:s'),
            'end_datetime' => $end->format('Y-m-d H:i:s'),
            'status' => 'blocked',
        ])->assertConflict()->assertJsonPath('code', 'EMPTY_LEG_AIRCRAFT_CONFLICT');
        $this->assertSame(0, DisponibilidadAeronave::query()->where('aircraft_id', $leg->aircraft_id)->count());
        $this->transition($leg, EmptyLegPublicationStatus::Cancelled);
        $this->assertSame('booked', $charter->fresh()->status);
        $this->assertDatabaseHas('empty_leg_bookings', ['id' => $booking, 'status' => 'cancelled']);
    }

    public function test_rollout_gate_and_database_guard_fail_closed(): void
    {
        $leg = $this->published(2);
        $this->withToken(TokenApi::issue($this->client()));
        config(['empty_legs.bookings_enabled' => false]);
        $this->getJson('/api/v1/client/empty-legs/'.$leg->id)->assertOk()
            ->assertJsonPath('empty_leg.publication.can_book', false);
        $this->hold($leg, 1)->assertServiceUnavailable();

        config(['empty_legs.bookings_enabled' => true]);
        DB::statement('ALTER TABLE aircraft_availability DISABLE TRIGGER empty_leg_guard_legacy_availability');
        $this->getJson('/api/v1/client/empty-legs/'.$leg->id)->assertOk()
            ->assertJsonPath('empty_leg.publication.can_book', false);
        $this->hold($leg, 1)->assertServiceUnavailable();
        DB::statement('ALTER TABLE aircraft_availability ENABLE TRIGGER empty_leg_guard_legacy_availability');

        $this->getJson('/api/v1/client/empty-legs/'.$leg->id)->assertOk()
            ->assertJsonPath('empty_leg.publication.can_book', true);
        $this->hold($leg, 1)->assertCreated();
        $block = $leg->protection()->firstOrFail();
        $this->withToken(TokenApi::issue(Usuario::factory()->create(['role' => 'admin'])));
        $this->postJson('/api/v1/admin/operations/aircraft-blocks/'.$block->id.'/release')->assertConflict();
        $this->assertSame('held', $block->fresh()->status);
        $this->expectException(QueryException::class);
        DB::transaction(fn () => $block->delete());
    }

    public function test_paused_commitment_prevents_a_second_publication_on_same_aircraft(): void
    {
        $leg = $this->published();
        $this->withToken(TokenApi::issue($this->client()));
        $this->hold($leg, 1)->assertCreated();
        $this->transition($leg, EmptyLegPublicationStatus::Paused);
        $this->withToken(TokenApi::issue($leg->provider->user));
        $copy = $this->postJson('/api/v1/operator/empty-legs', [
            'aircraft_id' => $leg->aircraft_id,
            'origin_airport_id' => $leg->origin_airport_id,
            'destination_airport_id' => $leg->destination_airport_id,
            'departure_at' => $leg->departure_at->toISOString(),
            'arrival_at' => $leg->arrival_at->toISOString(),
            'booking_deadline_at' => $leg->publication->booking_deadline_at->toISOString(),
            'offered_seats' => 2, 'price_per_seat_minor' => 100, 'currency' => 'MXN',
        ])->assertCreated()->json('empty_leg.id');
        $this->postJson('/api/v1/operator/empty-legs/'.$copy.'/publish')->assertConflict();
    }

    private function published(int $seats = 3, int $percent = 50, int $price = 245000): EmptyLeg
    {
        return $this->transition($this->leg($seats, $percent, $price), EmptyLegPublicationStatus::Published);
    }

    private function transition(EmptyLeg $leg, EmptyLegPublicationStatus $status): EmptyLeg
    {
        return app(EmptyLegService::class)->transition($leg->provider_id, $leg->id, $status, 'Cambio de prueba');
    }

    private function hold(EmptyLeg $leg, int $quantity, string $key = 'hold')
    {
        return $this->postJson('/api/v1/client/empty-legs/'.$leg->id.'/bookings', ['quantity' => $quantity], ['Idempotency-Key' => $key]);
    }
}
