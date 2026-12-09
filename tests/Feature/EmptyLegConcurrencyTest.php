<?php

namespace Tests\Feature;

use App\Enumeraciones\EmptyLegPublicationStatus;
use App\Modelos\Aeronave;
use App\Modelos\AircraftAvailabilityBlock;
use App\Modelos\EmptyLeg;
use App\Modelos\Reserva;
use App\Modelos\SolicitudVuelo;
use App\Modelos\TokenApi;
use App\Servicios\EmptyLegs\EmptyLegService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\EmptyLegBookingFixtures;
use Tests\TestCase;

class EmptyLegConcurrencyTest extends TestCase
{
    use EmptyLegBookingFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('EMPTY_LEG_CONCURRENCY_TEST') !== '1' || DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Opt in with a dedicated, already migrated PostgreSQL test database.');
        }

        $target = DB::selectOne('select current_database() as name, inet_server_addr() is null as socket');
        $this->assertSame('empty_legs_5a_concurrency', $target->name);
        $this->assertTrue($target->socket);
        $this->assertTrue(app()->environment('testing'));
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

        return Reserva::query()->create([
            'client_id' => $client->id, 'flight_request_id' => $flight->id,
            'provider_id' => $leg->provider_id, 'aircraft_id' => $leg->aircraft_id,
            'reservation_code' => 'RACE-'.Str::random(12), 'status' => 'pending_payment',
            'total_amount' => 100, 'currency' => 'MXN',
        ]);
    }

    private function race(EmptyLeg $leg, array $first, array $second): array
    {
        $workers = [];
        DB::beginTransaction();
        try {
            Aeronave::query()->lockForUpdate()->findOrFail($leg->aircraft_id);

            foreach ([$first, $second] as $input) {
                $name = 'empty-leg-race-'.Str::random(12);
                $process = new Process([PHP_BINARY, base_path('tests/Support/empty_leg_concurrency_worker.php')], base_path());
                $process->setInput(json_encode($input + ['name' => $name], JSON_THROW_ON_ERROR));
                $workers[] = $process;
                $process->start();
                $this->awaitLock($name, $process);
            }

            DB::commit();

            return array_map(function (Process $process) {
                $this->assertSame(0, $process->wait(), $process->getErrorOutput());

                return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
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
