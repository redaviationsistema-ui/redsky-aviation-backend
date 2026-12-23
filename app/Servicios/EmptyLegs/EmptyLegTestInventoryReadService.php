<?php

namespace App\Servicios\EmptyLegs;

use App\Modelos\Aeronave;
use App\Modelos\EmptyLeg;
use App\Servicios\Administracion\FinancialEnvironmentService;
use App\Servicios\Aeronaves\AircraftEligibilityService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/** Read-only, provider-scoped source aircraft and TEST financial readiness contract. */
class EmptyLegTestInventoryReadService
{
    public function __construct(
        private readonly EmptyLegTestAuthorization $authorization,
        private readonly AircraftEligibilityService $eligibility,
        private readonly EmptyLegPaymentService $payments,
        private readonly FinancialEnvironmentService $financialEnvironment,
    ) {}

    public function forProvider(int $providerId): array
    {
        abort_unless($this->authorization->providerAuthorized($providerId), 403, 'EMPTY_LEG_TEST_PROVIDER_NOT_AUTHORIZED');

        $enabled = (bool) config('empty_legs.test_auto_inventory_enabled');
        $schemaReady = $this->authorization->schemaReady()
            && Schema::hasColumn('aircraft', 'test_source_aircraft_id')
            && Schema::hasTable('idempotency_keys') && Schema::hasTable('audit_logs');
        $sourceAircraft = $schemaReady ? Aeronave::query()
            ->where('provider_id', $providerId)->where('is_empty_leg_test', false)
            ->select([
                'id', 'provider_id', 'manufacturer', 'model', 'model_year', 'category', 'capacity',
                'base_airport', 'base_airport_id', 'range_km', 'speed_kmh', 'is_empty_leg_test',
            ])
            ->with([
                'baseAirport:id,icao',
                'images' => fn ($query) => $query->select([
                    'id', 'aircraft_id', 'kind', 'title', 'image_url', 'is_main', 'visible_to_client', 'sort_order',
                ])->where('visible_to_client', true)->whereNotNull('image_url')
                    ->orderByDesc('is_main')->orderBy('sort_order')->orderBy('id'),
            ])
            ->orderBy('id')->get() : collect();

        $reusable = $schemaReady ? Aeronave::query()->where('provider_id', $providerId)
            ->where('is_empty_leg_test', true)->whereNotNull('test_source_aircraft_id')
            ->where('status', 'inactive')->whereNull('approved_at')
            ->whereDoesntHave('documents')->whereDoesntHave('suscripcionesAeronave')
            ->with('images:id,aircraft_id,image_url,is_main,visible_to_client,sort_order')
            ->orderBy('id')->get()
            ->filter(fn (Aeronave $aircraft) => $this->eligibility->isSafeSyntheticTestAircraft($aircraft))
            ->keyBy('test_source_aircraft_id') : collect();

        $scopes = $this->authorization->providerAllowedScopes($providerId);
        $sourceRows = $sourceAircraft->map(function (Aeronave $source) use ($reusable): array {
            $preview = $this->syntheticPreflightCandidate($source);
            $preflight = $this->eligibility->evaluateSyntheticTest($preview, ['passengers' => 1]);
            $synthetic = $reusable->get((int) $source->id);

            return [
                'id' => (int) $source->id,
                'manufacturer' => $source->manufacturer,
                'model' => $source->model,
                'model_year' => $source->model_year,
                'category' => $source->category,
                'capacity' => (int) $source->capacity,
                'range_km' => $source->range_km === null ? null : (int) $source->range_km,
                'speed_kmh' => $source->speed_kmh === null ? null : (int) $source->speed_kmh,
                'base_airport' => $source->base_airport,
                'base_airport_id' => $source->base_airport_id,
                'images' => $source->images->map(fn ($image) => [
                    'kind' => $image->kind,
                    'title' => $image->title,
                    'image_url' => $image->image_url,
                    'is_main' => (bool) $image->is_main,
                ])->values()->all(),
                'publication_eligibility' => [
                    'state' => 'preflight',
                    'aircraft_preflight_eligible' => (bool) ($preflight['eligible'] ?? false),
                    'reason_codes' => $preflight['reason_codes'] ?? [],
                    'final_route_and_schedule_validation_required' => true,
                ],
                'test_representation' => $synthetic ? [
                    'id' => (int) $synthetic->id,
                    'manufacturer' => $synthetic->manufacturer,
                    'model' => $synthetic->model,
                    'category' => $synthetic->category,
                    'capacity' => (int) $synthetic->capacity,
                    'is_test' => true,
                ] : null,
            ];
        })->values()->all();

        $global = $this->financialEnvironment->status();
        $stripe = $global['configuration']['stripe_test'] ?? [];
        $financialReasons = $this->payments->readinessReasons('test');
        $paymentsAvailable = (bool) ($global['availability']['stripe_test']['empty_legs'] ?? false)
            && $financialReasons === [];
        $unavailableReasons = [];
        if (! $enabled) $unavailableReasons[] = 'empty_leg_test_auto_inventory_disabled';
        if (! $schemaReady) $unavailableReasons[] = 'empty_leg_test_schema_unavailable';
        if ($sourceRows === []) $unavailableReasons[] = 'empty_leg_test_source_aircraft_unavailable';
        $testReasons = array_values(array_diff($global['unavailable_reasons']['test'] ?? [], [
            // Charter and Empty Legs are independent products. Do not surface Charter readiness
            // as a reason that blocks or mislabels this Empty Legs TEST form.
            'charter_test_payments_disabled',
        ]));

        return [
            'provider_id' => $providerId,
            'provider_authorized_scope' => count($scopes['allowed_scopes']) > 1 ? 'both' : 'test',
            'provider_authorized_scopes' => $scopes['allowed_scopes'],
            'feature_enabled' => $enabled,
            'generator_available' => $enabled && $schemaReady && $sourceRows !== [],
            'source_aircraft' => $sourceRows,
            'unavailable_reasons' => array_values(array_unique($unavailableReasons)),
            'financial_environment' => [
                'stripe_mode' => 'test',
                'product_configuration' => [
                    'product' => 'empty_legs',
                    'bookings_enabled' => (bool) config('empty_legs.bookings_enabled'),
                    'payments_enabled' => (bool) config('empty_legs.payments_enabled'),
                    'mode_payments_enabled' => (bool) config('empty_legs.test_payments_enabled'),
                ],
                'credentials_compatible' => (bool) ($stripe['credentials_compatible'] ?? false),
                'webhook_configured' => (bool) ($stripe['webhook_configured'] ?? false),
                'connectivity_verified' => false,
                'connectivity_check_performed' => false,
                'payments_available' => $paymentsAvailable,
                'unavailable_reasons' => array_values(array_unique([...$testReasons, ...$financialReasons])),
            ],
        ];
    }

    private function syntheticPreflightCandidate(Aeronave $source): Aeronave
    {
        $candidate = new Aeronave([
            'provider_id' => $source->provider_id,
            'manufacturer' => $source->manufacturer,
            'model' => $source->model,
            'model_year' => $source->model_year,
            'category' => $source->category,
            'registration' => 'TST-PREFLIGHT',
            'capacity' => $source->capacity,
            'base_airport' => $source->base_airport,
            'base_airport_id' => $source->base_airport_id,
            'range_km' => $source->range_km,
            'speed_kmh' => $source->speed_kmh,
            'status' => 'inactive',
            'approved_at' => null,
        ]);
        $candidate->forceFill(['is_empty_leg_test' => true, 'test_source_aircraft_id' => (int) $source->id]);
        $candidate->setRelation('provider', $source->provider);
        $candidate->setRelation('documents', new Collection);
        $candidate->setRelation('suscripcionesAeronave', new Collection);
        $candidate->setRelation('baseAirport', $source->baseAirport);

        return $candidate;
    }
}
