<?php

namespace App\Http\Controladores;

use App\Enumeraciones\EmptyLegPublicationStatus as Status;
use App\Http\Requests\SaveEmptyLegRequest;
use App\Modelos\Aeropuerto;
use App\Modelos\EmptyLeg;
use App\Servicios\EmptyLegs\EmptyLegAircraftProtection;
use App\Servicios\EmptyLegs\EmptyLegInventory;
use App\Servicios\EmptyLegs\EmptyLegService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EmptyLegControlador extends ControladorBase
{
    public function __construct(
        private readonly EmptyLegService $emptyLegs,
        private readonly EmptyLegInventory $inventory,
        private readonly EmptyLegAircraftProtection $protection,
    ) {}

    public function providerIndex(Request $request): JsonResponse
    {
        $legs = $this->emptyLegs->query()->where('provider_id', $this->resolvedProviderIdOrAbort($request, 403))
            ->latest('id')->paginate(20)->through(fn (EmptyLeg $leg) => $this->represent($leg));

        return $this->ok(['empty_legs' => $legs]);
    }

    public function providerShow(Request $request, int $leg): JsonResponse
    {
        $result = $this->emptyLegs->query()->where('provider_id', $this->resolvedProviderIdOrAbort($request, 403))->findOrFail($leg);

        return $this->ok(['empty_leg' => $this->represent($result)]);
    }

    public function store(SaveEmptyLegRequest $request): JsonResponse
    {
        $leg = $this->emptyLegs->save($this->resolvedProviderIdOrAbort($request, 403), null, $request->validated());

        return $this->ok(['empty_leg' => $this->represent($leg)], 201);
    }

    public function update(SaveEmptyLegRequest $request, int $leg): JsonResponse
    {
        $result = $this->emptyLegs->save($this->resolvedProviderIdOrAbort($request, 403), $leg, $request->validated());

        return $this->ok(['empty_leg' => $this->represent($result)]);
    }

    public function transition(Request $request, int $leg, string $action): JsonResponse
    {
        $target = match ($action) {
            'publish' => Status::Published,
            'pause' => Status::Paused,
            'cancel' => Status::Cancelled,
        };
        $reason = $target === Status::Cancelled
            ? $request->validate(['reason' => ['required', 'string', 'max:500']])['reason']
            : null;
        $result = $this->emptyLegs->transition($this->resolvedProviderIdOrAbort($request, 403), $leg, $target, $reason);

        return $this->ok(['empty_leg' => $this->represent($result)]);
    }

    public function clientIndex(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'origin_airport_id' => ['sometimes', 'integer', 'min:1'],
            'destination_airport_id' => ['sometimes', 'integer', 'min:1'],
            'after_id' => ['sometimes', 'integer', 'min:1'],
            'limit' => ['sometimes', 'integer', 'between:1,50'],
        ]);
        $limit = (int) ($filters['limit'] ?? 20);
        $query = $this->emptyLegs->catalog()->where('id', '>', $filters['after_id'] ?? 0);
        foreach (['origin_airport_id', 'destination_airport_id'] as $field) {
            if (isset($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }

        $legs = $query->lazyById(50)->filter(fn (EmptyLeg $leg) => $this->emptyLegs->isVisible($leg))
            ->take($limit + 1)->collect();
        $page = $legs->take($limit);
        $canBook = $page->isNotEmpty() && $this->protection->ready();

        return $this->ok([
            'empty_legs' => $page->map(fn (EmptyLeg $leg) => $this->represent($leg, client: true, canBook: $canBook))->values(),
            'next_after_id' => $legs->count() > $limit ? $page->last()->id : null,
        ]);
    }

    public function clientShow(int $leg): JsonResponse
    {
        $result = $this->emptyLegs->catalog()->findOrFail($leg);
        abort_unless($this->emptyLegs->isVisible($result), 404);

        return $this->ok(['empty_leg' => $this->represent($result, client: true, canBook: $this->protection->ready())]);
    }

    public function adminIndex(): JsonResponse
    {
        $legs = $this->emptyLegs->query()->latest('id')->paginate(20)
            ->through(fn (EmptyLeg $leg) => $this->represent($leg));

        return $this->ok(['empty_legs' => $legs]);
    }

    public function adminShow(int $leg): JsonResponse
    {
        return $this->ok(['empty_leg' => $this->represent($this->emptyLegs->query()->findOrFail($leg))]);
    }

    private function represent(EmptyLeg $leg, bool $client = false, bool $canBook = false): array
    {
        $publication = $leg->publication;
        $data = [
            'id' => $leg->id,
            'aircraft' => $leg->aircraft->only(['id', 'model', 'category', 'capacity']),
            'origin_airport' => $this->airport($leg->originAirport),
            'destination_airport' => $this->airport($leg->destinationAirport),
            'departure_at' => $leg->departure_at->toISOString(),
            'arrival_at' => $leg->arrival_at->toISOString(),
            'publication' => [
                'status' => $publication->status->value,
                'offered_seats' => $publication->offered_seats,
                'price_per_seat_minor' => $publication->price_per_seat_minor,
                'currency' => $publication->currency,
                'deposit_percent' => $publication->deposit_percent,
                'booking_deadline_at' => $publication->booking_deadline_at->toISOString(),
                'published_at' => $publication->published_at?->toISOString(),
            ],
        ];

        if ($client) {
            $stock = $this->inventory->fromCounts($publication);
            $data['publication'] += $stock + [
                'can_book' => $canBook
                    && $stock['available_seats'] > 0
                    && in_array($publication->currency, config('empty_legs.currencies'), true),
            ];
        } else {
            $data['provider_id'] = $leg->provider_id;
            $data['publication']['cancelled_at'] = $publication->cancelled_at?->toISOString();
            $data['publication']['cancellation_reason'] = $publication->cancellation_reason;
        }

        return $data;
    }

    private function airport(Aeropuerto $airport): array
    {
        return $airport->only(['id', 'iata', 'icao', 'name', 'city', 'country', 'timezone']);
    }
}
