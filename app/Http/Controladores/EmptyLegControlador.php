<?php

namespace App\Http\Controladores;

use App\Enumeraciones\EmptyLegPublicationStatus as Status;
use App\Http\Requests\SaveEmptyLegRequest;
use App\Modelos\Aeropuerto;
use App\Modelos\EmptyLeg;
use App\Modelos\Usuario;
use App\Servicios\EmptyLegs\EmptyLegAircraftProtection;
use App\Servicios\EmptyLegs\EmptyLegInventory;
use App\Servicios\EmptyLegs\EmptyLegSyntheticInventoryService;
use App\Servicios\EmptyLegs\EmptyLegTestInventoryReadService;
use App\Servicios\EmptyLegs\EmptyLegTimezone;
use App\Servicios\EmptyLegs\EmptyLegTestAuthorization;
use App\Servicios\EmptyLegs\ProviderEmptyLegCapabilitiesReadService;
use App\Servicios\EmptyLegs\EmptyLegService;
use App\Servicios\Reservas\IdempotencyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EmptyLegControlador extends ControladorBase
{
    public function __construct(
        private readonly EmptyLegService $emptyLegs,
        private readonly EmptyLegInventory $inventory,
        private readonly EmptyLegAircraftProtection $protection,
        private readonly IdempotencyService $idempotency,
        private readonly EmptyLegSyntheticInventoryService $syntheticInventory,
    ) {}

    public function providerIndex(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', 'string', 'in:all,draft,published,paused,cancelled,expired,completed,archived,deleted'],
            'scope' => ['sometimes', 'in:live,test'],
        ]);
        $status = $filters['status'] ?? 'all';
        $providerId = $this->resolvedProviderIdOrAbort($request, 403);
        $testAuthorization = app(\App\Servicios\EmptyLegs\EmptyLegTestAuthorization::class);
        $allowedScopes = $testAuthorization->providerAllowedScopes($providerId)['allowed_scopes'];
        if (isset($filters['scope'])) {
            abort_unless(in_array($filters['scope'], $allowedScopes, true), 403, 'empty_leg_provider_scope_not_authorized');
            $requestedScopes = [$filters['scope']];
        } else {
            $requestedScopes = $allowedScopes;
        }
        $query = $this->emptyLegs->query()->where('provider_id', $providerId)
            ->whereIn('is_test', array_map(static fn (string $scope): bool => $scope === 'test', $requestedScopes));
        if ($status === 'deleted') {
            $query->withTrashed()->whereNotNull('deleted_at')
                ->whereHas('publication', fn ($publication) => $publication->where('status', Status::Draft->value));
        } elseif ($status === 'archived') {
            $query->whereHas('publication', fn ($publication) => $publication->whereNotNull('archived_at'));
        } else {
            $query->whereHas('publication', fn ($publication) => $publication->whereNull('archived_at'));
            if (in_array($status, ['draft', 'cancelled'], true)) {
                $query->whereHas('publication', fn ($publication) => $publication->where('status', $status));
            } elseif (in_array($status, ['published', 'paused'], true)) {
                $now = now('UTC')->format('Y-m-d H:i:sP');
                $query->whereHas('publication', fn ($publication) => $publication->where('status', $status)->where('booking_deadline_at', '>', $now))
                    ->where('departure_at', '>', $now)
                    ->whereNotExists(fn ($completion) => $completion->selectRaw('1')->from('empty_leg_operational_completions')
                        ->whereColumn('empty_leg_operational_completions.empty_leg_id', 'empty_legs.id'));
            } elseif ($status === 'expired') {
                $now = now('UTC')->format('Y-m-d H:i:sP');
                $query->whereHas('publication', fn ($publication) => $publication->whereIn('status', ['published', 'paused'])
                    ->where(fn ($dates) => $dates->where('booking_deadline_at', '<=', $now)->orWhereHas('emptyLeg', fn ($leg) => $leg->where('departure_at', '<=', $now))));
            } elseif ($status === 'completed') {
                $query->whereExists(fn ($completion) => $completion->selectRaw('1')->from('empty_leg_operational_completions')
                    ->whereColumn('empty_leg_operational_completions.empty_leg_id', 'empty_legs.id'));
            }
        }
        $legs = $query
            ->latest('id')->paginate(20)->through(fn (EmptyLeg $leg) => $this->represent($leg));

        return $this->ok(['empty_legs' => $legs]);
    }

    public function testInventory(Request $request, EmptyLegTestInventoryReadService $inventory): JsonResponse
    {
        $providerId = $this->resolvedProviderIdOrAbort($request, 403);

        return $this->ok(['test_inventory' => $inventory->forProvider($providerId)]);
    }

    public function providerCapabilities(Request $request, ProviderEmptyLegCapabilitiesReadService $capabilities): JsonResponse
    {
        $providerId = $this->resolvedProviderIdOrAbort($request, 403);
        $provider = \App\Modelos\Proveedor::query()->findOrFail($providerId);

        return $this->ok(['provider_capabilities' => $capabilities->forProvider($provider)]);
    }

    public function archive(Request $request, int $leg): JsonResponse
    {
        $result = $this->emptyLegs->archive($this->resolvedProviderIdOrAbort($request, 403), $leg);

        return $this->ok(['empty_leg' => $this->represent($result)]);
    }

    public function restore(Request $request, int $leg): JsonResponse
    {
        $result = $this->emptyLegs->restore($this->resolvedProviderIdOrAbort($request, 403), $leg);

        return $this->ok(['empty_leg' => $this->represent($result)]);
    }

    public function destroyDraft(Request $request, int $leg): JsonResponse
    {
        $this->emptyLegs->deleteDraft($this->resolvedProviderIdOrAbort($request, 403), $leg);

        return $this->ok(['deleted' => true]);
    }

    public function permanentlyDelete(Request $request, int $leg): JsonResponse
    {
        $request->validate(['confirmation' => ['required', 'string', 'in:ELIMINAR']]);
        $actor = $request->user();
        abort_unless($actor instanceof Usuario, 401, 'Unauthenticated.');

        $this->emptyLegs->permanentlyDelete(
            $this->resolvedProviderIdOrAbort($request, 403),
            $leg,
            $actor,
            $request->ip(),
            $request->userAgent(),
            $request->header('X-Request-ID'),
        );

        return $this->ok(['deleted' => true, 'id' => $leg]);
    }

    public function providerShow(Request $request, int $leg): JsonResponse
    {
        $providerId = $this->resolvedProviderIdOrAbort($request, 403);
        $result = $this->emptyLegs->query()->withTrashed()->where('provider_id', $providerId)
            ->findOrFail($leg);
        abort_unless(app(EmptyLegTestAuthorization::class)->providerCanAccessScope($providerId, (bool) $result->is_test), 404);

        return $this->ok(['empty_leg' => $this->represent($result)]);
    }

    public function store(SaveEmptyLegRequest $request): JsonResponse
    {
        $providerId = $this->resolvedProviderIdOrAbort($request, 403);
        $data = $request->validated();
        if (filled($data['aircraft_reference_id'] ?? null)) {
            abort_unless(app(EmptyLegTestAuthorization::class)->providerAuthorized($providerId),
                403, 'EMPTY_LEG_TEST_PROVIDER_NOT_AUTHORIZED');
            abort_unless((bool) config('empty_legs.test_auto_inventory_enabled'),
                503, 'EMPTY_LEG_TEST_AUTO_INVENTORY_DISABLED');
            $idempotencyKey = trim((string) $request->header('Idempotency-Key', ''));
            abort_unless(strlen($idempotencyKey) >= 8 && strlen($idempotencyKey) <= 128,
                422, 'EMPTY_LEG_TEST_AUTO_INVENTORY_IDEMPOTENCY_KEY_REQUIRED');

            return $this->idempotency->replayOrRun(
                $request,
                'empty_leg.test_auto_inventory.create',
                '',
                ['provider_id' => $providerId, ...$data],
                function () use ($request, $providerId, $data): JsonResponse {
                    $result = $this->syntheticInventory->createDraft(
                        $request->user(),
                        $providerId,
                        (int) $data['aircraft_reference_id'],
                        $data,
                        $request->ip(),
                        $request->userAgent(),
                        $request->header('X-Request-ID'),
                    );
                    $leg = $result['empty_leg'];

                    return $this->ok([
                        'empty_leg' => $this->represent($leg),
                        'financial_scope' => 'test',
                        'test_inventory' => [
                            'source_aircraft_id' => $result['source_aircraft_id'],
                            'aircraft_id' => (int) $result['aircraft']->id,
                            'aircraft_created' => $result['aircraft_created'],
                            'synthetic' => true,
                            'operationally_approved' => false,
                            'documents_created' => false,
                            'subscriptions_created' => false,
                        ],
                    ], 201);
                },
            );
        }

        $commercialAircraft = \App\Modelos\Aeronave::query()
            ->where('provider_id', $providerId)
            ->where('is_empty_leg_test', false)
            ->whereKey((int) ($data['aircraft_id'] ?? 0))
            ->firstOrFail();
        abort_unless(app(EmptyLegTestAuthorization::class)->providerCommerciallyApproved($providerId), 403,
            'provider_commercial_approval_required');
        $data['aircraft_id'] = (int) $commercialAircraft->id;
        $leg = $this->emptyLegs->save($providerId, null, $data);

        return $this->ok([
            'empty_leg' => $this->represent($leg),
            'financial_scope' => 'live',
        ], 201);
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
        $query = $this->emptyLegs->catalog((int) $request->user()->id)->where('id', '>', $filters['after_id'] ?? 0);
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

    public function clientShow(Request $request, int $leg): JsonResponse
    {
        $result = $this->emptyLegs->catalog((int) $request->user()->id)->findOrFail($leg);
        abort_unless($this->emptyLegs->isVisible($result), 404);

        return $this->ok(['empty_leg' => $this->represent($result, client: true, canBook: $this->protection->ready())]);
    }

    public function adminIndex(): JsonResponse
    {
        $legs = $this->emptyLegs->query()->withTrashed()->where('is_test', false)->latest('id')->paginate(20)
            ->through(fn (EmptyLeg $leg) => $this->represent($leg));

        return $this->ok(['empty_legs' => $legs]);
    }

    public function adminShow(int $leg): JsonResponse
    {
        return $this->ok(['empty_leg' => $this->represent($this->emptyLegs->query()->withTrashed()->where('is_test', false)->findOrFail($leg))]);
    }

    private function represent(EmptyLeg $leg, bool $client = false, bool $canBook = false): array
    {
        $publication = $leg->publication;
        $displayStatus = $this->displayStatus($leg);
        $data = [
            'id' => $leg->id,
            'aircraft' => $leg->aircraft->only(['id', 'model', 'category', 'capacity']),
            'origin_airport' => $this->airport($leg->originAirport, EmptyLegTimezone::effective(
                $leg->origin_timezone, $leg->originAirport->timezone,
            )),
            'destination_airport' => $this->airport($leg->destinationAirport, EmptyLegTimezone::effective(
                $leg->destination_timezone, $leg->destinationAirport->timezone,
            )),
            'origin_timezone' => EmptyLegTimezone::effective($leg->origin_timezone, $leg->originAirport->timezone),
            'destination_timezone' => EmptyLegTimezone::effective($leg->destination_timezone, $leg->destinationAirport->timezone),
            'departure_at' => $leg->departure_at->toISOString(),
            'arrival_at' => $leg->arrival_at->toISOString(),
            'deleted_at' => $leg->deleted_at?->toISOString(),
            'publication' => [
                'status' => $publication->status->value,
                'display_status' => $displayStatus,
                'archived_at' => $publication->archived_at?->toISOString(),
                'offered_seats' => $publication->offered_seats,
                'price_per_seat_minor' => $publication->price_per_seat_minor,
                'currency' => $publication->currency,
                'deposit_percent' => $publication->deposit_percent,
                'booking_deadline_at' => $publication->booking_deadline_at->toISOString(),
                'published_at' => $publication->published_at?->toISOString(),
            ],
        ];

        $stock = $this->inventory->fromCounts($publication);
        $data['publication'] += $stock;
        $availabilityStatus = $this->availabilityStatus($leg, $stock, $client ? $canBook : null, $displayStatus);
        $data['publication']['availability_status'] = $availabilityStatus;

        if ($client) {
            $data['publication']['can_book'] = $availabilityStatus === 'available';
        } else {
            $data['is_test'] = (bool) $leg->is_test;
            $data['financial_scope'] = $leg->is_test ? 'test' : 'live';
            $data['provider_id'] = $leg->provider_id;
            $data['publication']['allowed_actions'] = $this->emptyLegs->allowedActions($leg);
            if ($publication->archived_at) {
                $blockedReason = $this->emptyLegs->permanentDeletionBlockReason($leg, $publication);
                if ($blockedReason !== null) {
                    $data['publication']['blocked_actions'] = ['force_delete' => $blockedReason];
                }
            }
            $data['publication']['cancelled_at'] = $publication->cancelled_at?->toISOString();
            $data['publication']['cancellation_reason'] = $publication->cancellation_reason;
        }

        return $data;
    }

    private function availabilityStatus(EmptyLeg $leg, array $stock, ?bool $bookingReady, string $displayStatus): string
    {
        $publication = $leg->publication;

        if ($displayStatus === 'cancelled') {
            return 'cancelled';
        }
        if ($displayStatus === 'expired' || $publication->booking_deadline_at->isPast()) {
            return 'closed';
        }
        if (in_array($displayStatus, ['deleted', 'archived', 'completed', 'paused', 'draft'], true)
            || $leg->departure_at->isPast()) {
            return 'off_sale';
        }
        if (! is_int($publication->offered_seats)
            || ! is_int($stock['held_seats'] ?? null)
            || ! is_int($stock['confirmed_seats'] ?? null)
            || ! is_int($stock['available_seats'] ?? null)) {
            return 'unknown';
        }
        if (! config('empty_legs.bookings_enabled')) {
            return 'bookings_disabled';
        }
        if ($bookingReady === false || ! in_array($publication->currency, config('empty_legs.currencies'), true)) {
            return 'booking_unavailable';
        }
        if ($stock['available_seats'] === 0) {
            return 'sold_out';
        }

        return 'available';
    }

    private function displayStatus(EmptyLeg $leg): string
    {
        if ($leg->trashed()) return 'deleted';
        if ($leg->publication->archived_at) return 'archived';
        if ($leg->publication->status === Status::Cancelled) return 'cancelled';
        if (\App\Modelos\EmptyLegOperationalCompletion::query()->where('empty_leg_id', $leg->id)->exists()) return 'completed';
        if ($leg->publication->status !== Status::Draft && ($leg->publication->booking_deadline_at->isPast() || $leg->departure_at->isPast())) return 'expired';

        return $leg->publication->status->value;
    }

    private function airport(Aeropuerto $airport, ?string $effectiveTimezone = null): array
    {
        $data = $airport->only(['id', 'iata', 'icao', 'name', 'city', 'country', 'timezone']);

        return array_replace($data, [
            'catalog_timezone' => $airport->timezone,
            'timezone' => $effectiveTimezone ?? EmptyLegTimezone::effective(null, $airport->timezone),
        ]);
    }
}
