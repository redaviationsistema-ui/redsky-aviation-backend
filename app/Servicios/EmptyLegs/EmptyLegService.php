<?php

namespace App\Servicios\EmptyLegs;

use App\Enumeraciones\EmptyLegBookingStatus as BookingStatus;
use App\Enumeraciones\EmptyLegPublicationStatus as Status;
use App\Modelos\Aeronave;
use App\Modelos\EmptyLeg;
use App\Modelos\EmptyLegPublication;
use App\Servicios\Aeronaves\AircraftAvailabilityService;
use App\Servicios\Aeronaves\AircraftEligibilityService;
use App\Servicios\Vuelos\FlightRouteService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class EmptyLegService
{
    public function __construct(
        private readonly AircraftAvailabilityService $availability,
        private readonly AircraftEligibilityService $eligibility,
        private readonly FlightRouteService $routes,
        private readonly EmptyLegInventory $inventory,
        private readonly EmptyLegAircraftProtection $protection,
        private readonly EmptyLegEventOutbox $events,
    ) {}

    public function query(): Builder
    {
        return EmptyLeg::query()->with(['aircraft.provider', 'aircraft.documents', 'aircraft.baseAirport', 'originAirport', 'destinationAirport', 'publication', 'protection']);
    }

    public function catalog(): Builder
    {
        $now = now('UTC')->toImmutable();

        return $this->query()->with(['publication' => fn ($query) => $this->inventory->withCounts($query->getQuery(), $now)])
            ->whereHas('publication', fn (Builder $query) => $query
                ->where('status', Status::Published->value)
                ->where('booking_deadline_at', '>', now('UTC')->format('Y-m-d H:i:sP')));
    }

    public function isVisible(EmptyLeg $leg): bool
    {
        try {
            return $leg->publication->status === Status::Published
                && $leg->publication->booking_deadline_at->isFuture()
                && $leg->departure_at->isFuture()
                && $this->isEligible($leg, $this->canonicalRoute($leg));
        } catch (HttpResponseException $exception) {
            if ($exception->getResponse()->getStatusCode() !== 422) {
                throw $exception;
            }

            return false;
        } catch (HttpExceptionInterface $exception) {
            if ($exception->getStatusCode() !== 422) {
                throw $exception;
            }

            return false;
        }
    }

    public function save(int $providerId, ?int $id, array $data): EmptyLeg
    {
        return DB::transaction(function () use ($providerId, $id, $data) {
            $leg = $id === null
                ? new EmptyLeg
                : EmptyLeg::query()->where('provider_id', $providerId)->lockForUpdate()->findOrFail($id);
            $publication = $leg->exists ? $leg->publication : new EmptyLegPublication;

            abort_unless($publication->status->isEditable(), 409, 'Solo se pueden editar borradores o publicaciones pausadas.');

            foreach (['departure_at', 'arrival_at', 'booking_deadline_at'] as $field) {
                if (isset($data[$field])) {
                    $data[$field] = CarbonImmutable::parse($data[$field])->utc()->startOfSecond();
                }
            }

            $leg->provider_id = $providerId;
            $leg->fill(Arr::only($data, $leg->getFillable()));
            $publication->fill(Arr::only($data, $publication->getFillable()));

            $aircraft = Aeronave::query()->where('provider_id', $providerId)
                ->lockForUpdate()->findOrFail($leg->aircraft_id);

            if ($leg->exists) {
                $stock = $this->inventory->snapshot($publication, now('UTC')->toImmutable());
                $committed = $stock['held_seats'] + $stock['confirmed_seats'];
                abort_if($publication->offered_seats < $committed, 409, 'El cupo es menor que los compromisos vigentes.');
                abort_if($committed > 0 && $leg->isDirty(), 409, 'El tramo tiene compromisos vigentes y no se puede reprogramar.');
            }

            $this->validateSchedule($leg, $publication, $aircraft);
            $this->canonicalRoute($leg);
            $leg->save();
            $leg->publication()->save($publication);

            return $this->query()->findOrFail($leg->id);
        }, 3);
    }

    public function transition(int $providerId, int $id, Status $target, ?string $reason): EmptyLeg
    {
        return DB::transaction(function () use ($providerId, $id, $target, $reason) {
            $leg = EmptyLeg::query()->where('provider_id', $providerId)->lockForUpdate()->findOrFail($id);
            $publication = $leg->publication;

            if ($publication->status === $target) {
                return $this->query()->findOrFail($id);
            }

            abort_unless($publication->status->canTransitionTo($target), 409, 'Transición de publicación no permitida.');

            if ($target === Status::Published) {
                $aircraft = Aeronave::query()->where('provider_id', $providerId)
                    ->lockForUpdate()->findOrFail($leg->aircraft_id);
                $leg->setRelation('aircraft', $aircraft);
                $this->validateSchedule($leg, $publication, $aircraft);
                abort_unless($this->isEligible($leg, $this->canonicalRoute($leg)), 409, 'La aeronave no es elegible o no está disponible.');
                abort_if($this->hasPublishedOverlap($leg), 409, 'Ya existe un Empty Leg publicado para esa ventana.');

                $publication->published_at = now('UTC');
            }

            if ($target === Status::Cancelled) {
                $this->protection->lockAircraft($leg);
                $now = now('UTC')->toImmutable();
                abort_if($publication->bookings()->where('status', BookingStatus::Confirmed->value)->exists(), 409, 'El vuelo tiene reservas confirmadas y requiere un proceso de cancelación comercial.');
                $publication->cancelled_at = $now;
                $publication->cancellation_reason = $reason;
                foreach ($publication->bookings()->expiring($now)->get() as $expired) {
                    $this->events->record('empty_legs.booking.expired', 'booking', (int) $expired->id,
                        'booking-expired:'.$expired->id.':'.$expired->expires_at->getTimestamp(),
                        ['booking_id' => (int) $expired->id, 'publication_id' => (int) $publication->id]);
                }
                foreach ($publication->bookings()->where('status', BookingStatus::Held->value)
                    ->where('expires_at', '>', $now->format('Y-m-d H:i:sP'))->get() as $held) {
                    $this->events->record('empty_legs.booking.cancelled', 'booking', (int) $held->id,
                        'publication-cancelled:'.$publication->id.':booking:'.$held->id,
                        ['booking_id' => (int) $held->id, 'publication_id' => (int) $publication->id]);
                }
                $this->cancelHeldBookings($leg, $publication, $now, $reason);
            }

            $previous = $publication->status;
            $publication->status = $target;
            $publication->save();

            $eventType = match ($target) {
                Status::Published => $previous === Status::Paused ? 'empty_legs.publication.resumed' : 'empty_legs.publication.published',
                Status::Paused => 'empty_legs.publication.paused',
                Status::Cancelled => 'empty_legs.publication.cancelled',
                default => null,
            };
            if ($eventType) {
                $this->events->record($eventType, 'publication', (int) $publication->id,
                    'publication-transition:'.$publication->id.':'.$previous->value.':'.$target->value.':'.($publication->updated_at?->timestamp ?? time()),
                    ['publication_id' => (int) $publication->id, 'empty_leg_id' => (int) $leg->id]);
            }

            return $this->query()->findOrFail($id);
        }, 3);
    }

    private function cancelHeldBookings(EmptyLeg $leg, EmptyLegPublication $publication, CarbonImmutable $now, ?string $reason): void
    {
        $instant = $now->format('Y-m-d H:i:sP');
        $publication->bookings()->expiring($now)->update(['status' => BookingStatus::Expired->value, 'updated_at' => $instant]);
        $publication->bookings()->where('status', BookingStatus::Held->value)->update([
            'status' => BookingStatus::Cancelled->value,
            'cancelled_at' => $instant,
            'cancellation_reason' => $reason,
            'updated_at' => $instant,
        ]);
        $this->protection->synchronize($leg, $now);
    }

    private function validateSchedule(EmptyLeg $leg, EmptyLegPublication $publication, Aeronave $aircraft): void
    {
        $errors = [];
        if (! $leg->departure_at->isFuture()) {
            $errors['departure_at'] = 'La salida debe estar en el futuro.';
        }
        if ($leg->arrival_at->lessThanOrEqualTo($leg->departure_at)) {
            $errors['arrival_at'] = 'La llegada debe ser posterior a la salida.';
        }
        if (! $publication->booking_deadline_at->isFuture() || $publication->booking_deadline_at->greaterThanOrEqualTo($leg->departure_at)) {
            $errors['booking_deadline_at'] = 'El cierre debe estar en el futuro y ser anterior a la salida.';
        }
        if ($publication->offered_seats > $aircraft->capacity) {
            $errors['offered_seats'] = 'El cupo excede la capacidad de la aeronave.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function canonicalRoute(EmptyLeg $leg): array
    {
        return $this->routes->buildCanonicalRoute([
            'origin_airport_id' => $leg->origin_airport_id,
            'destination_airport_id' => $leg->destination_airport_id,
            'trip_type' => 'one_way',
        ]);
    }

    private function isEligible(EmptyLeg $leg, array $route): bool
    {
        $aircraft = $leg->aircraft;

        if ((int) $aircraft->provider_id !== (int) $leg->provider_id || ! $aircraft->isAdministrativelyApproved()) {
            return false;
        }

        // Charter stores and compares its availability windows in the application timezone.
        $start = $leg->departure_at->setTimezone(config('app.timezone'));
        $end = $leg->arrival_at->setTimezone(config('app.timezone'));
        $available = $this->availability->applyAvailabilityConstraints(Aeronave::query()->whereKey($aircraft->id), $start, $end, $leg->protection?->id)->exists();

        return $this->eligibility->evaluate($aircraft, [
            'route' => $route,
            'passengers' => $leg->publication->offered_seats,
            'precomputed_availability_conflict' => ! $available,
        ])['eligible'];
    }

    private function hasPublishedOverlap(EmptyLeg $leg): bool
    {
        return EmptyLeg::query()->where('aircraft_id', $leg->aircraft_id)
            ->whereKeyNot($leg->id)
            ->where('departure_at', '<', $leg->arrival_at->format('Y-m-d H:i:sP'))
            ->where('arrival_at', '>', $leg->departure_at->format('Y-m-d H:i:sP'))
            ->whereHas('publication', fn (Builder $query) => $query->where('status', Status::Published->value))
            ->exists();
    }
}
