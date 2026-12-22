<?php

namespace App\Http\Controladores;

use App\Enumeraciones\EmptyLegBookingStatus as Status;
use App\Http\Requests\CreateEmptyLegBookingRequest;
use App\Http\Requests\SaveEmptyLegPassengersRequest;
use App\Http\Resources\EmptyLegBookingResource;
use App\Modelos\EmptyLeg;
use App\Modelos\EmptyLegBooking;
use App\Servicios\EmptyLegs\EmptyLegBookingService;
use App\Servicios\EmptyLegs\EmptyLegContractService;
use App\Servicios\EmptyLegs\EmptyLegTestAuthorization;
use App\Servicios\Reservas\IdempotencyService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class EmptyLegBookingControlador extends ControladorBase
{
    public function __construct(
        private readonly EmptyLegBookingService $bookings,
        private readonly IdempotencyService $idempotency,
        private readonly EmptyLegContractService $contracts,
        private readonly EmptyLegTestAuthorization $testAuthorization,
    ) {}

    public function store(CreateEmptyLegBookingRequest $request, int $leg): JsonResponse
    {
        $quantity = (int) $request->validated('quantity');

        return $this->idempotency->replayOrRun(
            $request,
            'empty_leg_booking.create',
            '',
            ['empty_leg_id' => $leg, 'quantity' => $quantity],
            function () use ($request, $leg, $quantity) {
                $result = $this->bookings->create($request->user()->id, $leg, $quantity);

                return $this->ok([
                    'booking' => EmptyLegBookingResource::make($result['booking'], $result['server_time'], owner: true),
                    'inventory' => $result['inventory'],
                    'server_time' => $result['server_time']->toISOString(),
                ], 201);
            },
        );
    }

    public function clientIndex(Request $request): JsonResponse
    {
        return $this->listing($this->forClient($request), now('UTC')->toImmutable(), owner: true);
    }

    public function clientShow(Request $request, int $booking): JsonResponse
    {
        return $this->detail($this->forClient($request)->findOrFail($booking), owner: true);
    }

    public function passengers(SaveEmptyLegPassengersRequest $request, int $booking): JsonResponse
    {
        return $this->detail($this->bookings->replacePassengers(
            $request->user()->id, $booking, $request->validated('passengers')
        ), owner: true);
    }

    public function cancel(Request $request, int $booking): JsonResponse
    {
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:500']])['reason'] ?? null;

        return $this->detail($this->bookings->cancel($request->user()->id, $booking, $reason), owner: true);
    }

    public function providerIndex(Request $request, int $leg): JsonResponse
    {
        $providerId = $this->resolvedProviderIdOrAbort($request, 403);
        $classifiedTestProvider = $this->testAuthorization->providerHasTestClassification($providerId);
        abort_if($classifiedTestProvider && ! $this->testAuthorization->providerAuthorized($providerId), 404);
        $testScope = $classifiedTestProvider;
        $result = EmptyLeg::query()->where('provider_id', $providerId)->where('is_test', $testScope)->findOrFail($leg);

        return $this->listing(
            $this->bookings->query()->where('publication_id', $result->publication->id)->where('is_test', $testScope),
            now('UTC')->toImmutable()
        );
    }

    public function providerShow(Request $request, int $booking): JsonResponse
    {
        $providerId = $this->resolvedProviderIdOrAbort($request, 403);
        $classifiedTestProvider = $this->testAuthorization->providerHasTestClassification($providerId);
        abort_if($classifiedTestProvider && ! $this->testAuthorization->providerAuthorized($providerId), 404);

        return $this->detail($this->bookings->query()->whereHas('publication.emptyLeg', fn (Builder $query) => $query
            ->where('provider_id', $providerId)->where('is_test', $classifiedTestProvider))
            ->where('is_test', $classifiedTestProvider)->findOrFail($booking));
    }

    public function adminIndex(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::enum(Status::class)],
            'provider_id' => ['sometimes', 'integer', 'min:1'],
            'publication_id' => ['sometimes', 'integer', 'min:1'],
            'created_from' => ['sometimes', 'date_format:Y-m-d'],
            'created_to' => ['sometimes', 'date_format:Y-m-d', ...($request->has('created_from') ? ['after_or_equal:created_from'] : [])],
        ]);
        $now = now('UTC')->toImmutable();
        $query = $this->bookings->query()->where('is_test', false)
            ->when(isset($filters['provider_id']), fn (Builder $query) => $query->whereHas(
                'publication.emptyLeg', fn (Builder $leg) => $leg->where('provider_id', $filters['provider_id'])
            ))
            ->when(isset($filters['publication_id']), fn (Builder $query) => $query->where('publication_id', $filters['publication_id']))
            ->when(isset($filters['created_from']), fn (Builder $query) => $query->where(
                'created_at', '>=', CarbonImmutable::parse($filters['created_from'], 'UTC')->format('Y-m-d H:i:sP')
            ))
            ->when(isset($filters['created_to']), fn (Builder $query) => $query->where(
                'created_at', '<', CarbonImmutable::parse($filters['created_to'], 'UTC')->addDay()->format('Y-m-d H:i:sP')
            ));

        match ($filters['status'] ?? null) {
            null => null,
            'held' => $query->where('status', Status::Held->value)->where('expires_at', '>', $now->format('Y-m-d H:i:sP')),
            'expired' => $query->where(fn (Builder $query) => $query->where('status', Status::Expired->value)
                ->orWhere(fn (Builder $stale) => $stale->expiring($now))),
            default => $query->where('status', $filters['status']),
        };

        return $this->listing($query, $now);
    }

    public function adminShow(int $booking): JsonResponse
    {
        $record = $this->bookings->query()->where('is_test', false)->findOrFail($booking);

        return $this->detail($record, contractState: $this->contracts->adminState($record));
    }

    private function forClient(Request $request): Builder
    {
        return $this->bookings->queryForClient((int) $request->user()->id)->with('passengers');
    }

    private function listing(Builder $query, CarbonImmutable $now, bool $owner = false): JsonResponse
    {
        return $this->ok([
            'bookings' => $query->latest('id')->paginate(20)->withQueryString()
                ->through(fn (EmptyLegBooking $booking) => EmptyLegBookingResource::make($booking, $now, $owner)),
            'server_time' => $now->toISOString(),
        ]);
    }

    private function detail(EmptyLegBooking $booking, bool $owner = false, ?array $contractState = null): JsonResponse
    {
        $now = now('UTC')->toImmutable();

        $data = [
            'booking' => EmptyLegBookingResource::make($booking, $now, $owner),
            'server_time' => $now->toISOString(),
        ];
        if ($contractState !== null) {
            $data['contract_state'] = $contractState;
        }

        return $this->ok($data);
    }
}
