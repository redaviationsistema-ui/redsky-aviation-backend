<?php

namespace App\Http\Controladores;

use App\Enumeraciones\EmptyLegBookingStatus;
use App\Modelos\EmptyLeg;
use App\Modelos\EmptyLegBooking;
use App\Modelos\EmptyLegOperationalCompletion;
use App\Modelos\EmptyLegRescheduleProposal;
use App\Servicios\EmptyLegs\EmptyLegEventOutbox;
use App\Servicios\EmptyLegs\EmptyLegTestAuthorization;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EmptyLegOperationalControlador extends ControladorBase
{
    public function __construct(private readonly EmptyLegEventOutbox $events, private readonly EmptyLegTestAuthorization $testAuthorization) {}

    public function completeProvider(Request $request, int $leg): JsonResponse
    {
        $providerId = $request->user()->resolvedProviderId();
        abort_unless($providerId, 403);
        abort_unless(EmptyLeg::query()->where('provider_id', $providerId)->whereKey($leg)->exists(), 404);

        return $this->complete($request, $leg);
    }

    public function completeAdmin(Request $request, int $leg): JsonResponse
    {
        abort_unless(EmptyLeg::query()->whereKey($leg)->exists(), 404);

        return $this->complete($request, $leg);
    }

    public function providerCompletions(Request $request): JsonResponse
    {
        $providerId = $request->user()->resolvedProviderId();
        abort_unless($providerId, 403);
        abort_if($this->testAuthorization->providerHasTestClassification((int) $providerId), 404);

        return $this->ok(['completions' => EmptyLegOperationalCompletion::query()
            ->whereIn('empty_leg_id', EmptyLeg::query()->select('id')->where('provider_id', $providerId)->where('is_test', false))
            ->latest('completed_at')->paginate(25)]);
    }

    public function adminCompletions(): JsonResponse
    {
        return $this->ok(['completions' => EmptyLegOperationalCompletion::query()
            ->whereIn('empty_leg_id', EmptyLeg::query()->select('id')->where('is_test', false))
            ->latest('completed_at')->paginate(25)]);
    }

    private function complete(Request $request, int $legId): JsonResponse
    {
        $data = $request->validate([
            'service_performed' => ['required', 'accepted'],
            'completion_note' => ['required', 'string', 'min:15', 'max:2000'],
        ]);
        $result = DB::transaction(function () use ($request, $legId, $data) {
            $leg = EmptyLeg::query()->lockForUpdate()->with('publication')->findOrFail($legId);
            abort_unless(! $leg->is_test && ! $leg->publication->is_test, 404);
            abort_unless($leg->departure_at->lessThanOrEqualTo(now('UTC')), 409, 'El vuelo aún no llega a su fecha de salida.');
            abort_unless($leg->publication->status->value !== 'cancelled', 409, 'No se puede completar una publicación cancelada.');
            abort_if($leg->publication->bookings()->where('status', EmptyLegBookingStatus::Held->value)
                ->where('expires_at', '>', now('UTC'))->exists(), 409, 'Hay apartados vigentes que deben resolverse antes del cierre operativo.');

            $completion = EmptyLegOperationalCompletion::query()->firstOrCreate(
                ['empty_leg_id' => $leg->id],
                ['completed_by_user_id' => $request->user()->id, 'completion_note' => trim($data['completion_note']), 'completed_at' => now('UTC')],
            );
            if ($completion->wasRecentlyCreated) {
                $leg->publication->bookings()->where('status', EmptyLegBookingStatus::Confirmed->value)
                    ->orderBy('id')->get(['id', 'publication_id'])->each(function (EmptyLegBooking $booking) {
                        $this->events->record('empty_legs.flight.completed', 'booking', (int) $booking->id,
                            'flight-completed:'.$booking->id,
                            ['booking_id' => (int) $booking->id, 'publication_id' => (int) $booking->publication_id]);
                    });
            }

            return $completion;
        }, 3);

        return $this->ok(['completion' => $result, 'financial_obligations_changed' => false]);
    }

    public function createRescheduleProposal(Request $request, int $booking): JsonResponse
    {
        $user = $request->user();
        $providerId = $user->resolvedProviderId();
        abort_unless($providerId, 403);
        $classifiedTestProvider = $this->testAuthorization->providerHasTestClassification((int) $providerId);
        abort_if($classifiedTestProvider && ! $this->testAuthorization->providerAuthorized((int) $providerId), 404);
        $row = EmptyLegBooking::query()->with('publication.emptyLeg')
            ->whereHas('publication.emptyLeg', fn ($query) => $query->where('provider_id', $providerId))
            ->where('is_test', $classifiedTestProvider)->findOrFail($booking);
        abort_unless($classifiedTestProvider
            ? $this->testAuthorization->bookingIsSynthetic($row)
            : ! $row->is_test, 404);
        abort_unless($row->status === EmptyLegBookingStatus::Confirmed, 409, 'Solo se pueden proponer cambios para reservaciones confirmadas.');
        $data = $request->validate([
            'proposed_departure_at' => ['required', 'date'],
            'proposed_arrival_at' => ['required', 'date', 'after:proposed_departure_at'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ]);
        foreach (['proposed_departure_at', 'proposed_arrival_at'] as $field) {
            abort_if(! preg_match('/(?:Z|[+-]\d{2}:\d{2})$/', (string) $data[$field]), 422,
                $field.' debe incluir zona horaria explícita.');
        }
        $departure = CarbonImmutable::parse($data['proposed_departure_at'])->utc()->startOfSecond();
        $arrival = CarbonImmutable::parse($data['proposed_arrival_at'])->utc()->startOfSecond();
        throw_if($departure->isPast() || $arrival->lessThanOrEqualTo($departure), ValidationException::withMessages([
            'proposed_departure_at' => 'La propuesta debe contener fechas futuras en UTC.',
        ]));

        $proposal = DB::transaction(function () use ($row, $user, $departure, $arrival, $data) {
            $locked = EmptyLegBooking::query()->with('publication.emptyLeg')->lockForUpdate()->findOrFail($row->id);
            abort_unless($locked->status === EmptyLegBookingStatus::Confirmed, 409);
            abort_if(EmptyLegRescheduleProposal::query()->where('booking_id', $locked->id)->where('status', 'proposed')->exists(), 409,
                'Ya existe una propuesta pendiente para esta reservación.');
            $leg = $locked->publication->emptyLeg;
            $proposal = EmptyLegRescheduleProposal::query()->create([
                'uuid' => (string) Str::uuid(), 'booking_id' => $locked->id, 'created_by_user_id' => $user->id,
                'original_departure_at' => $leg->departure_at, 'original_arrival_at' => $leg->arrival_at,
                'proposed_departure_at' => $departure, 'proposed_arrival_at' => $arrival,
                'reason' => trim($data['reason']), 'status' => 'proposed',
            ]);
            $this->events->record('empty_legs.reschedule.proposed', 'booking', (int) $locked->id,
                'reschedule-proposed:'.$proposal->uuid,
                ['booking_id' => (int) $locked->id, 'publication_id' => (int) $locked->publication_id, 'reschedule_proposal_uuid' => $proposal->uuid]);

            return $proposal;
        }, 3);

        return $this->ok(['proposal' => $proposal, 'operation_changed' => false], 201);
    }

    public function providerProposals(Request $request, int $booking): JsonResponse
    {
        $providerId = $request->user()->resolvedProviderId();
        abort_unless($providerId, 403);
        $classifiedTestProvider = $this->testAuthorization->providerHasTestClassification((int) $providerId);
        abort_if($classifiedTestProvider && ! $this->testAuthorization->providerAuthorized((int) $providerId), 404);
        $owned = EmptyLegBooking::query()->whereKey($booking)
            ->where('is_test', $classifiedTestProvider)
            ->whereHas('publication.emptyLeg', fn ($query) => $query->where('provider_id', $providerId)
                ->where('is_test', $classifiedTestProvider))->exists();
        abort_unless($owned, 404);

        return $this->ok(['proposals' => EmptyLegRescheduleProposal::query()->where('booking_id', $booking)->latest('id')->paginate(25)]);
    }

    public function clientProposals(Request $request, int $booking): JsonResponse
    {
        $row = EmptyLegBooking::query()->whereKey($booking)->where('client_id', $request->user()->id)->firstOrFail();
        $this->testAuthorization->assertBookingScope($row, (int) $request->user()->id, (bool) $row->is_test);

        return $this->ok(['proposals' => EmptyLegRescheduleProposal::query()->where('booking_id', $booking)->latest('id')->paginate(25)]);
    }

    public function adminProposals(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['sometimes', 'in:proposed,accepted,rejected'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);

        return $this->ok(['proposals' => EmptyLegRescheduleProposal::query()
            ->whereHas('booking', fn ($booking) => $booking->where('is_test', false))
            ->when(isset($data['status']), fn ($query) => $query->where('status', $data['status']))
            ->latest('id')->paginate((int) ($data['per_page'] ?? 25))]);
    }

    public function decideRescheduleProposal(Request $request, int $booking, string $proposal): JsonResponse
    {
        $decision = (string) $request->route('decision');
        abort_unless(in_array($decision, ['accept', 'reject'], true), 404);
        $row = EmptyLegBooking::query()->where('client_id', $request->user()->id)->findOrFail($booking);
        $this->testAuthorization->assertBookingScope($row, (int) $request->user()->id, (bool) $row->is_test);
        $proposalRow = EmptyLegRescheduleProposal::query()->where('booking_id', $row->id)->where('uuid', $proposal)->firstOrFail();
        $result = DB::transaction(function () use ($request, $proposalRow, $decision) {
            $locked = EmptyLegRescheduleProposal::query()->lockForUpdate()->findOrFail($proposalRow->id);
            if ($locked->status !== 'proposed') {
                abort_unless($locked->status === ($decision === 'accept' ? 'accepted' : 'rejected'), 409, 'La propuesta ya recibió otra decisión.');

                return $locked;
            }
            $locked->status = $decision === 'accept' ? 'accepted' : 'rejected';
            $locked->decided_by_user_id = $request->user()->id;
            $locked->decided_at = now('UTC');
            $locked->save();
            $event = $decision === 'accept' ? 'empty_legs.reschedule.accepted' : 'empty_legs.reschedule.rejected';
            $this->events->record($event, 'booking', (int) $locked->booking_id,
                'reschedule-decision:'.$locked->uuid.':'.$locked->status,
                ['booking_id' => (int) $locked->booking_id, 'reschedule_proposal_uuid' => $locked->uuid]);

            return $locked;
        }, 3);

        return $this->ok(['proposal' => $result, 'operation_changed' => false]);
    }
}
