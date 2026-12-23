<?php

namespace App\Servicios\EmptyLegs;

use App\Enumeraciones\EmptyLegBookingStatus as Status;
use App\Modelos\EmptyLeg;
use App\Modelos\EmptyLegBooking;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EmptyLegBookingService
{
    public function __construct(
        private readonly EmptyLegService $legs,
        private readonly EmptyLegInventory $inventory,
        private readonly EmptyLegAircraftProtection $protection,
        private readonly EmptyLegBookingPrice $prices,
        private readonly EmptyLegEventOutbox $events,
        private readonly EmptyLegTestAuthorization $testAuthorization,
    ) {}

    public function query(): Builder
    {
        return EmptyLegBooking::query()->with(['publication.emptyLeg.aircraft', 'publication.emptyLeg.originAirport', 'publication.emptyLeg.destinationAirport']);
    }

    public function queryForClient(int $clientId): Builder
    {
        $query = $this->query()->where('client_id', $clientId);
        if (! $this->testAuthorization->userHasTestClassification($clientId)) {
            return $query->where('is_test', false);
        }
        if (! $this->testAuthorization->userAuthorized($clientId)) {
            return $query->whereRaw('1 = 0');
        }

        $query->where('is_test', true)
            ->whereHas('publication', fn (Builder $publication) => $publication->where('is_test', true)
                ->whereColumn('empty_leg_publications.is_test', 'empty_leg_bookings.is_test')
                ->whereHas('emptyLeg.aircraft', fn (Builder $aircraft) => $aircraft->where('is_empty_leg_test', true)));
        if (config('financial_environment.environment') === 'demo') {
            return $query;
        }

        return $query->whereHas('publication.emptyLeg.aircraft.provider.testAuthorization', fn (Builder $provider) => $provider->where('active', true));
    }

    public function create(int $clientId, int $legId, int $quantity): array
    {
        // Idempotency owns the outer transaction. Inventory locks use the same
        // order everywhere: leg, aircraft, booking (when needed), protection.
        return DB::transaction(function () use ($clientId, $legId, $quantity) {
            abort_unless($this->protection->ready(), 503, 'La protección operativa de apartados no está habilitada o disponible.');
            $leg = EmptyLeg::query()->lockForUpdate()->findOrFail($legId);
            $leg->loadMissing('aircraft');
            $testAccount = $this->testAuthorization->userAuthorized($clientId);
            $testClassified = $this->testAuthorization->userHasTestClassification($clientId);
            $testLeg = (bool) $leg->is_test;
            abort_unless($testLeg === (bool) $leg->aircraft->is_empty_leg_test, 404);
            if ($testLeg) abort_unless($testAccount && $this->testAuthorization->legIsSynthetic($leg), 404);
            else abort_unless(! $testClassified, 404);
            $publication = $leg->publication;
            $this->testAuthorization->assertPublicationCompatible($publication);
            $leg->setRelation('aircraft', $this->protection->lockAircraft($leg));

            $now = now('UTC')->toImmutable();
            $stock = $this->inventory->snapshot($publication, $now);

            abort_unless($this->legs->isVisible($leg), 409, 'El vuelo no está disponible para nuevos apartados.');
            abort_unless(min($leg->departure_at, $publication->booking_deadline_at)->isAfter($now), 409, 'El plazo para apartar ha terminado.');

            if ($quantity > $stock['available_seats']) {
                throw new HttpResponseException(response()->json([
                    'success' => false, 'code' => 'EMPTY_LEG_INSUFFICIENT_SEATS',
                    'message' => 'No hay suficientes lugares para este apartado.',
                    'inventory' => $stock, 'server_time' => $now->toISOString(),
                ], 409));
            }

            $numberOfHolds = $publication->bookings()->where('client_id', $clientId)
                ->where('status', Status::Held->value)->where('expires_at', '>', $now->format('Y-m-d H:i:sP'))->count();
            abort_if($numberOfHolds >= max(1, config('empty_legs.max_active_holds_per_publication')), 409, 'Alcanzaste el límite de apartados vigentes para este vuelo.');

            $expires = min(
                $now->addMinutes(max(1, min(60, config('empty_legs.hold_minutes'))))->startOfSecond(),
                $publication->booking_deadline_at,
                $leg->departure_at,
            );

            // Scope is derived above from persisted Laravel authorization and must
            // survive the composite publication/is_test foreign key. Keep this
            // internal field outside the model's general mass-assignment surface.
            $booking = $publication->bookings()->forceCreate([
                'folio' => (string) Str::uuid(),
                'client_id' => $clientId,
                'is_test' => $testLeg,
                'quantity' => $quantity,
                'status' => Status::Held,
                'expires_at' => $expires,
                ...$this->prices->snapshot($publication, $quantity),
            ]);
            $this->events->record('empty_legs.booking.held', 'booking', (int) $booking->id,
                'booking-held:'.$booking->id, ['booking_id' => (int) $booking->id, 'publication_id' => (int) $publication->id]);
            $this->protection->synchronize($leg, $now);

            return [
                'booking' => $this->query()->with('passengers')->findOrFail($booking->id),
                'inventory' => $this->inventory->snapshot($publication, $now),
                'server_time' => $now,
            ];
        }, 3);
    }

    public function replacePassengers(int $clientId, int $bookingId, array $passengers): EmptyLegBooking
    {
        return $this->mutateOwned($clientId, $bookingId, function (EmptyLegBooking $booking, EmptyLeg $leg, CarbonImmutable $now) use ($passengers) {
            abort_unless($booking->effectiveStatus($now) === Status::Held, 409, 'El apartado ya no permite editar pasajeros.');
            abort_if(count($passengers) > $booking->quantity, 422, 'La cantidad de pasajeros supera los lugares apartados.');

            $existing = $booking->passengers()->orderBy('position')->get(['full_name'])->pluck('full_name')->all();
            $incoming = array_values(array_map(fn ($p) => trim((string) ($p['full_name'] ?? '')), $passengers));
            if ($existing === $incoming) return;
            $booking->passengers()->delete();
            foreach (array_values($passengers) as $index => $passenger) {
                $booking->passengers()->create([
                    'position' => $index + 1,
                    'full_name' => $passenger['full_name'],
                ]);
            }
            $this->events->record('empty_legs.booking.passengers_updated', 'booking', (int) $booking->id,
                'booking-passengers:'.$booking->id.':'.hash('sha256', json_encode($incoming)),
                ['booking_id' => (int) $booking->id, 'publication_id' => (int) $booking->publication_id, 'passenger_count' => count($incoming)]);
        });
    }

    public function cancel(int $clientId, int $bookingId, ?string $reason): EmptyLegBooking
    {
        return $this->mutateOwned($clientId, $bookingId, function (EmptyLegBooking $booking, EmptyLeg $leg, CarbonImmutable $now) use ($reason) {
            if ($booking->status === Status::Cancelled) {
                return;
            }

            abort_unless($booking->effectiveStatus($now) === Status::Held, 409, 'El apartado ya no se puede cancelar.');
            $booking->status = Status::Cancelled;
            $booking->cancelled_at = $now;
            $booking->cancellation_reason = $reason;
            $booking->save();
            $this->events->record('empty_legs.booking.cancelled', 'booking', (int) $booking->id,
                'booking-cancelled:'.$booking->id, ['booking_id' => (int) $booking->id, 'publication_id' => (int) $booking->publication_id]);
            $this->protection->synchronize($leg, $now);
        });
    }

    public function expire(): int
    {
        $count = 0;
        $scanTime = now('UTC')->toImmutable();

        EmptyLeg::query()->whereHas('publication.bookings', fn (Builder $query) => $query->expiring($scanTime))
            ->select('id')->chunkById(100, function ($legs) use (&$count) {
                foreach ($legs as $candidate) {
                    $count += DB::transaction(function () use ($candidate) {
                        $leg = EmptyLeg::query()->lockForUpdate()->findOrFail($candidate->id);
                        $this->protection->lockAircraft($leg);
                        $now = now('UTC')->toImmutable();
                        $expiring = $leg->publication->bookings()->expiring($now)->get();
                        foreach ($expiring as $booking) {
                            $this->events->record('empty_legs.booking.expired', 'booking', (int) $booking->id,
                                'booking-expired:'.$booking->id.':'.$booking->expires_at->getTimestamp(),
                                ['booking_id' => (int) $booking->id, 'publication_id' => (int) $booking->publication_id]);
                        }
                        $expired = $leg->publication->bookings()->expiring($now)->update([
                            'status' => Status::Expired->value,
                            'updated_at' => $now->format('Y-m-d H:i:sP'),
                        ]);
                        $this->protection->synchronize($leg, $now);

                        return $expired;
                    }, 3);
                }
            });

        return $count;
    }

    private function mutateOwned(int $clientId, int $bookingId, callable $mutation): EmptyLegBooking
    {
        $existing = EmptyLegBooking::query()->with('publication')->where('client_id', $clientId)->findOrFail($bookingId);
        $this->testAuthorization->assertBookingScope($existing, $clientId, (bool) $existing->is_test);

        return DB::transaction(function () use ($clientId, $bookingId, $existing, $mutation) {
            $leg = EmptyLeg::query()->lockForUpdate()->findOrFail($existing->publication->empty_leg_id);
            $this->protection->lockAircraft($leg);
            $booking = EmptyLegBooking::query()->where('client_id', $clientId)->lockForUpdate()->findOrFail($bookingId);
            $mutation($booking, $leg, now('UTC')->toImmutable());

            return $this->query()->with('passengers')->findOrFail($bookingId);
        }, 3);
    }
}
