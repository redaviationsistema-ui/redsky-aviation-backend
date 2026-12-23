<?php

namespace App\Servicios\EmptyLegs;

use App\Enumeraciones\EmptyLegBookingStatus as BookingStatus;
use App\Enumeraciones\EmptyLegPublicationStatus as Status;
use App\Modelos\Aeronave;
use App\Modelos\EmptyLeg;
use App\Modelos\EmptyLegPublication;
use App\Modelos\EmptyLegOperationalCompletion;
use App\Modelos\EmptyLegPaymentAttempt;
use App\Modelos\EmptyLegRefund;
use App\Modelos\EmptyLegFinancialException;
use App\Modelos\RegistroAuditoria;
use App\Modelos\Usuario;
use App\Servicios\Aeronaves\AircraftAvailabilityService;
use App\Servicios\Aeronaves\AircraftEligibilityService;
use App\Servicios\Vuelos\FlightRouteService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
        $now = now('UTC')->toImmutable();

        return EmptyLeg::query()->with([
            'aircraft.provider',
            'aircraft.documents',
            'aircraft.baseAirport',
            'originAirport',
            'destinationAirport',
            'publication' => fn ($query) => $this->inventory->withCounts($query->getQuery(), $now),
            'protection',
        ]);
    }

    public function catalog(?int $clientId = null): Builder
    {
        $now = now('UTC')->toImmutable();

        $query = $this->query()
            ->whereHas('publication', fn (Builder $query) => $query
                ->whereColumn('empty_leg_publications.is_test', 'empty_legs.is_test')
                ->where('status', Status::Published->value)
                ->whereNull('archived_at')
                ->where('booking_deadline_at', '>', now('UTC')->format('Y-m-d H:i:sP')));
        return $clientId === null ? $query->where('empty_legs.is_test', false)
            : app(EmptyLegTestAuthorization::class)->scopeForClient($query, $clientId);
    }

    /** Preflight only; publishing still validates the complete route and schedule. */
    public function aircraftPublicationPreflight(Aeronave $aircraft): array
    {
        $testAuthorization = app(EmptyLegTestAuthorization::class);
        if ((bool) $aircraft->is_empty_leg_test && $testAuthorization->providerAuthorized((int) $aircraft->provider_id)
            && $this->eligibility->isSafeSyntheticTestAircraft($aircraft)) {
            return $this->eligibility->evaluateSyntheticTest($aircraft, ['passengers' => 1]);
        }

        return $this->eligibility->evaluate($aircraft, ['passengers' => 1]);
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

            abort_if($publication->archived_at, 409, 'Una publicación archivada no se puede editar.');
            abort_if($leg->exists && $this->isTerminal($leg, $publication) && $publication->status !== Status::Cancelled,
                409, 'Una publicación vencida o completada no se puede editar.');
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
            $testAuth = app(EmptyLegTestAuthorization::class);
            $testProvider = $testAuth->providerAuthorized($providerId);
            abort_unless((bool) $aircraft->is_empty_leg_test === $testProvider, 409, 'empty_leg_aircraft_scope_mismatch');
            if ($leg->exists) abort_unless((bool) $leg->is_test === $testProvider && (bool) $publication->is_test === $testProvider, 409, 'empty_leg_scope_immutable');
            else {
                $leg->is_test = $testProvider;
                $publication->is_test = $testProvider;
            }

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
            $this->assertProviderScope($providerId, $leg);
            $publication = $leg->publication;

            abort_if($publication->archived_at, 409, 'Restaura la publicación antes de cambiar su estado.');

            if ($publication->status === $target) {
                return $this->query()->findOrFail($id);
            }

            abort_if($this->isTerminal($leg, $publication), 409, 'Una publicación cancelada, vencida o completada solo puede archivarse.');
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

    public function archive(int $providerId, int $id): EmptyLeg
    {
        return DB::transaction(function () use ($providerId, $id) {
            $leg = EmptyLeg::query()->where('provider_id', $providerId)->lockForUpdate()->findOrFail($id);
            $this->assertProviderScope($providerId, $leg);
            $publication = $leg->publication()->lockForUpdate()->firstOrFail();
            $bookingIds = $publication->bookings()->orderBy('id')->lockForUpdate()->pluck('id');
            if ($bookingIds->isNotEmpty()) {
                EmptyLegPaymentAttempt::query()->whereIn('booking_id', $bookingIds)->orderBy('id')->lockForUpdate()->get(['id']);
                EmptyLegRefund::query()->whereIn('booking_id', $bookingIds)->orderBy('id')->lockForUpdate()->get(['id']);
                EmptyLegFinancialException::query()->whereIn('booking_id', $bookingIds)->orderBy('id')->lockForUpdate()->get(['id']);
            }
            abort_if($publication->archived_at, 409, 'La publicación ya está archivada.');
            abort_unless($this->isTerminal($leg, $publication), 409, 'Solo se pueden archivar publicaciones canceladas, vencidas o completadas.');
            abort_if($this->hasPendingObligations($publication), 409, 'La publicación tiene reservaciones u obligaciones financieras pendientes.');

            $publication->archived_at = now('UTC');
            $publication->save();

            return $this->query()->findOrFail($id);
        }, 3);
    }

    public function restore(int $providerId, int $id): EmptyLeg
    {
        return DB::transaction(function () use ($providerId, $id) {
            $leg = EmptyLeg::query()->where('provider_id', $providerId)->lockForUpdate()->findOrFail($id);
            $this->assertProviderScope($providerId, $leg);
            $publication = $leg->publication()->lockForUpdate()->firstOrFail();
            abort_unless($publication->archived_at, 409, 'La publicación no está archivada.');
            $publication->archived_at = null;
            $publication->save();

            return $this->query()->findOrFail($id);
        }, 3);
    }

    public function deleteDraft(int $providerId, int $id): void
    {
        DB::transaction(function () use ($providerId, $id) {
            $leg = EmptyLeg::query()->where('provider_id', $providerId)->lockForUpdate()->findOrFail($id);
            $this->assertProviderScope($providerId, $leg);
            $publication = $leg->publication;
            abort_unless($publication->status === Status::Draft && ! $publication->archived_at, 409, 'Solo se pueden eliminar borradores no archivados.');
            abort_if($publication->bookings()->exists(), 409, 'El borrador conserva reservaciones históricas y no se puede eliminar.');
            abort_if($leg->protection()->exists() || EmptyLegOperationalCompletion::query()->where('empty_leg_id', $leg->id)->exists(), 409, 'El borrador tiene compromisos operativos.');

            $leg->delete();
        }, 3);
    }

    public function permanentlyDelete(
        int $providerId,
        int $id,
        Usuario $actor,
        ?string $ipAddress = null,
        ?string $userAgent = null,
        ?string $requestId = null,
    ): void {
        DB::transaction(function () use ($providerId, $id, $actor, $ipAddress, $userAgent, $requestId) {
            // Match booking, payment, transition, and archive lock order: leg, publication,
            // bookings, then their financial children. This serializes destructive actions.
            $leg = EmptyLeg::withTrashed()->where('provider_id', $providerId)->lockForUpdate()->findOrFail($id);
            $this->assertProviderScope($providerId, $leg);
            $publication = $leg->publication()->lockForUpdate()->firstOrFail();
            $bookingIds = $publication->bookings()->orderBy('id')->lockForUpdate()->pluck('id');

            if ($bookingIds->isNotEmpty()) {
                EmptyLegPaymentAttempt::query()->whereIn('booking_id', $bookingIds)->orderBy('id')->lockForUpdate()->get(['id']);
                EmptyLegRefund::query()->whereIn('booking_id', $bookingIds)->orderBy('id')->lockForUpdate()->get(['id']);
                EmptyLegFinancialException::query()->whereIn('booking_id', $bookingIds)->orderBy('id')->lockForUpdate()->get(['id']);
            }

            DB::table('aircraft_availability_blocks')->where('empty_leg_id', $leg->id)
                ->orderBy('id')->lockForUpdate()->get(['id']);
            DB::table('empty_leg_event_outbox')->where(function ($query) use ($leg, $publication) {
                $query->where(fn ($aggregate) => $aggregate->where('aggregate_type', 'empty_leg')->where('aggregate_id', $leg->id))
                    ->orWhere(fn ($aggregate) => $aggregate->where('aggregate_type', 'publication')->where('aggregate_id', $publication->id));
            })->whereNull('processed_at')->orderBy('id')->lockForUpdate()->get(['id']);

            $reason = $this->permanentDeletionBlockReason($leg, $publication);
            abort_if($reason !== null, 409, $reason);
            abort_unless(Schema::hasTable('audit_logs'), 503, 'La auditoría no está disponible; no se eliminó el Empty Leg.');

            RegistroAuditoria::query()->create([
                'user_id' => $actor->id,
                'action' => 'empty_leg.permanently_deleted',
                'module' => 'empty_legs',
                'entity' => 'empty_leg',
                'entity_id' => (string) $leg->id,
                'result' => 'success',
                'description' => 'El proveedor eliminó definitivamente un Empty Leg elegible.',
                'before' => [
                    'empty_leg_id' => $leg->id,
                    'publication_id' => $publication->id,
                    'provider_id' => $leg->provider_id,
                    'aircraft_id' => $leg->aircraft_id,
                    'aircraft_registration' => $leg->aircraft?->registration,
                    'origin_airport_id' => $leg->origin_airport_id,
                    'destination_airport_id' => $leg->destination_airport_id,
                    'departure_at' => $leg->departure_at?->toISOString(),
                    'publication_status' => $publication->status->value,
                    'archived_at' => $publication->archived_at?->toISOString(),
                    'deleted_at' => $leg->deleted_at?->toISOString(),
                ],
                'after' => null,
                'metadata' => ['operation' => 'physical_delete', 'scope' => 'empty_leg_and_dependent_publication'],
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
                'request_id' => $requestId,
            ]);

            try {
                $leg->forceDelete();
            } catch (QueryException) {
                abort(409, 'PostgreSQL encontró un registro relacionado que debe conservarse; no se eliminó el Empty Leg.');
            }
        }, 3);
    }

    private function assertProviderScope(int $providerId, EmptyLeg $leg): void
    {
        $authorization = app(EmptyLegTestAuthorization::class);
        if ($authorization->providerHasTestClassification($providerId)) {
            abort_unless($authorization->providerAuthorized($providerId) && (bool) $leg->is_test, 404);
            return;
        }

        abort_unless(! (bool) $leg->is_test, 404);
    }

    public function permanentDeletionBlockReason(EmptyLeg $leg, ?EmptyLegPublication $publication = null): ?string
    {
        $publication ??= $leg->publication;
        if (! $publication) {
            return 'No se encontró una publicación dependiente que pueda eliminarse de forma segura.';
        }

        $eligibleState = $publication->status === Status::Draft
            || $publication->status === Status::Cancelled
            || ($publication->archived_at && $this->isTerminal($leg, $publication));
        if (! $eligibleState) {
            return 'Solo se pueden eliminar definitivamente borradores, publicaciones canceladas o archivadas cuyo estado subyacente sea terminal.';
        }

        $bookingIds = DB::table('empty_leg_bookings')->where('publication_id', $publication->id)->pluck('id');
        if ($bookingIds->isNotEmpty()) {
            if (DB::table('empty_leg_passengers')->whereIn('booking_id', $bookingIds)->exists()) {
                return 'El Empty Leg conserva pasajeros asociados; se debe preservar ese historial.';
            }
            if (DB::table('empty_leg_payment_attempts')->whereIn('booking_id', $bookingIds)->exists()) {
                return 'El Empty Leg conserva intentos o registros de pago; se debe preservar su historial financiero.';
            }
            if (DB::table('empty_leg_refunds')->whereIn('booking_id', $bookingIds)->exists()) {
                return 'El Empty Leg conserva reembolsos; se debe preservar su historial financiero.';
            }
            if (DB::table('empty_leg_financial_exceptions')->whereIn('booking_id', $bookingIds)->exists()) {
                return 'El Empty Leg conserva excepciones financieras; se debe preservar su historial.';
            }
            if (DB::table('empty_leg_payment_reconciliations')->whereIn('payment_attempt_id', function ($query) use ($bookingIds) {
                $query->select('id')->from('empty_leg_payment_attempts')->whereIn('booking_id', $bookingIds);
            })->exists()) {
                return 'El Empty Leg conserva conciliaciones de pago; se debe preservar su historial financiero.';
            }
            if (DB::table('empty_leg_financial_audits')->whereIn('booking_id', $bookingIds)->exists()) {
                return 'El Empty Leg conserva auditorías financieras; se debe preservar su historial.';
            }
            if (DB::table('empty_leg_reschedule_proposals')->whereIn('booking_id', $bookingIds)->exists()) {
                return 'El Empty Leg conserva propuestas operativas; se debe preservar su historial.';
            }
            return 'El Empty Leg conserva reservaciones históricas; se debe preservar el historial del cliente.';
        }

        if (DB::table('empty_leg_payment_attempts')->whereIn('booking_id', function ($query) use ($publication) {
            $query->select('id')->from('empty_leg_bookings')->where('publication_id', $publication->id);
        })->exists()) {
            return 'El Empty Leg conserva intentos de pago; se debe preservar su historial financiero.';
        }
        if (DB::table('empty_leg_financial_exceptions')->whereIn('payment_attempt_id', function ($query) use ($publication) {
            $query->select('a.id')->from('empty_leg_payment_attempts as a')
                ->join('empty_leg_bookings as b', 'b.id', '=', 'a.booking_id')->where('b.publication_id', $publication->id);
        })->exists()) {
            return 'El Empty Leg conserva excepciones financieras; se debe preservar su historial.';
        }
        if (DB::table('empty_leg_operational_completions')->where('empty_leg_id', $leg->id)->exists()) {
            return 'El Empty Leg conserva una finalización operativa; se debe preservar su historial.';
        }
        if (DB::table('aircraft_availability_blocks')->where('empty_leg_id', $leg->id)->exists()) {
            return 'El Empty Leg conserva un bloque de disponibilidad activo o histórico; se debe liberar por el flujo operativo.';
        }
        if (DB::table('empty_leg_event_outbox')->where(function ($query) use ($leg, $publication) {
            $query->where(fn ($aggregate) => $aggregate->where('aggregate_type', 'empty_leg')->where('aggregate_id', $leg->id))
                ->orWhere(fn ($aggregate) => $aggregate->where('aggregate_type', 'publication')->where('aggregate_id', $publication->id));
        })->whereNull('processed_at')->exists()) {
            return 'El Empty Leg tiene eventos operativos pendientes; espera a que se procesen antes de eliminarlo.';
        }
        if (DB::table('empty_leg_notification_deliveries as deliveries')
            ->join('empty_leg_event_outbox as events', 'events.event_uuid', '=', 'deliveries.event_uuid')
            ->whereIn('deliveries.status', ['pending', 'processing', 'failed'])
            ->whereNull('deliveries.sent_at')
            ->where(function ($query) use ($leg, $publication) {
                $query->where(fn ($aggregate) => $aggregate->where('events.aggregate_type', 'empty_leg')->where('events.aggregate_id', $leg->id))
                    ->orWhere(fn ($aggregate) => $aggregate->where('events.aggregate_type', 'publication')->where('events.aggregate_id', $publication->id));
            })->exists()) {
            return 'El Empty Leg tiene notificaciones pendientes; espera a que se resuelvan antes de eliminarlo.';
        }
        if (DB::table('empty_leg_financial_audits')->whereIn('resource_type', ['EmptyLeg', 'EmptyLegPublication'])
            ->whereIn('resource_id', [(string) $leg->id, (string) $publication->id])->exists()) {
            return 'El Empty Leg conserva auditorías financieras directas; se debe preservar su historial.';
        }
        if (! Schema::hasTable('audit_logs')) {
            return 'La auditoría no está disponible; no se puede autorizar la eliminación definitiva.';
        }

        return null;
    }

    public function allowedActions(EmptyLeg $leg): array
    {
        $publication = $leg->publication;
        if ($leg->trashed() || ! $publication || $publication->archived_at) {
            $actions = $publication?->archived_at ? ['restore'] : [];

            return $this->withPermanentDeleteAction($actions, $leg, $publication);
        }

        if ($this->isTerminal($leg, $publication)) {
            $actions = $this->hasPendingObligations($publication) ? [] : ['archive'];

            return $this->withPermanentDeleteAction($actions, $leg, $publication);
        }

        $actions = [];
        if ($publication->status->isEditable()) {
            $actions[] = 'edit';
        }
        if ($publication->status->canTransitionTo(Status::Published)) $actions[] = 'publish';
        if ($publication->status->canTransitionTo(Status::Paused)) $actions[] = 'pause';
        if ($publication->status->canTransitionTo(Status::Cancelled)) $actions[] = 'cancel';
        if ($publication->status === Status::Draft && ! $publication->bookings()->exists()
            && ! $leg->protection()->exists()
            && ! EmptyLegOperationalCompletion::query()->where('empty_leg_id', $leg->id)->exists()) {
            $actions[] = 'delete';
        }
        if ($this->isTerminal($leg, $publication) && ! $this->hasPendingObligations($publication)) {
            $actions[] = 'archive';
        }

        return $this->withPermanentDeleteAction($actions, $leg, $publication);
    }

    private function withPermanentDeleteAction(array $actions, EmptyLeg $leg, ?EmptyLegPublication $publication): array
    {
        if ($this->permanentDeletionBlockReason($leg, $publication) === null) {
            $actions[] = 'force_delete';
        }

        return $actions;
    }

    private function isTerminal(EmptyLeg $leg, EmptyLegPublication $publication): bool
    {
        return $publication->status === Status::Cancelled
            || EmptyLegOperationalCompletion::query()->where('empty_leg_id', $leg->id)->exists()
            || ($publication->status !== Status::Draft && ($publication->booking_deadline_at->isPast() || $leg->departure_at->isPast()));
    }

    private function hasPendingObligations(EmptyLegPublication $publication): bool
    {
        $now = now('UTC')->format('Y-m-d H:i:sP');

        return $publication->bookings()->where(function ($query) use ($now) {
            $query->where('status', BookingStatus::Confirmed->value)
                ->orWhere(fn ($held) => $held->where('status', BookingStatus::Held->value)->where('expires_at', '>', $now))
                ->orWhereIn('financial_status', ['processing', 'refund_pending', 'review_required']);
        })->exists()
            || $publication->bookings()->whereHas('paymentAttempts', fn ($attempts) => $attempts->whereIn('status', ['creating', 'pending', 'requires_action', 'processing']))->exists()
            || $publication->bookings()->whereHas('refunds', fn ($refunds) => $refunds->whereIn('status', ['pending', 'processing']))->exists()
            || $publication->bookings()->whereHas('financialExceptions', fn ($exceptions) => $exceptions->whereNull('resolved_at'))->exists();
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
        if ((int) $aircraft->provider_id !== (int) $leg->provider_id) {
            return false;
        }

        $testAuthorization = app(EmptyLegTestAuthorization::class);
        if ((bool) $leg->is_test && ! $testAuthorization->providerAuthorized((int) $leg->provider_id)) return false;
        $syntheticTest = (bool) $leg->is_test && (bool) $aircraft->is_empty_leg_test
            && $testAuthorization->providerAuthorized((int) $leg->provider_id)
            && $this->eligibility->isSafeSyntheticTestAircraft($aircraft);
        if (! $syntheticTest && ! $aircraft->isAdministrativelyApproved()) return false;

        // Charter stores and compares its availability windows in the application timezone.
        $start = $leg->departure_at->setTimezone(config('app.timezone'));
        $end = $leg->arrival_at->setTimezone(config('app.timezone'));
        $available = $this->availability->applyAvailabilityConstraints(Aeronave::query()->whereKey($aircraft->id), $start, $end, $leg->protection?->id)->exists();

        $context = [
            'route' => $route,
            'passengers' => $leg->publication->offered_seats,
            'precomputed_availability_conflict' => ! $available,
        ];

        return ($syntheticTest
            ? $this->eligibility->evaluateSyntheticTest($aircraft, $context)
            : $this->eligibility->evaluate($aircraft, $context))['eligible'];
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
