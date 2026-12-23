<?php

namespace App\Servicios\EmptyLegs;

use App\Modelos\Aeronave;
use App\Servicios\Administracion\FinancialEnvironmentService;
use App\Servicios\Aeronaves\AircraftEligibilityService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/** Provider-owned fleet read with independent TEST generation and payment diagnostics. */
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
        // This read deliberately does not require the new source-trace column or Stripe.
        $sourceQueryAvailable = Schema::hasTable('aircraft')
            && Schema::hasColumns('aircraft', ['provider_id', 'is_empty_leg_test']);
        $traceabilityAvailable = $this->authorization->traceabilitySchemaReady();
        $generatorSchemaAvailable = $this->authorization->schemaReady()
            && $traceabilityAvailable
            && Schema::hasTable('idempotency_keys')
            && Schema::hasTable('audit_logs');

        $sourceColumns = [
            'id', 'provider_id', 'manufacturer', 'model', 'model_year', 'category', 'capacity',
            'base_airport', 'base_airport_id', 'range_km', 'speed_kmh', 'is_empty_leg_test',
        ];
        if (Schema::hasColumn('aircraft', 'registration')) $sourceColumns[] = 'registration';
        $sourceAircraft = $sourceQueryAvailable
            ? Aeronave::query()->where('provider_id', $providerId)->where('is_empty_leg_test', false)
                ->select($sourceColumns)
                ->with([
                    'baseAirport:id,icao',
                    'images' => fn ($query) => $query->select([
                        'id', 'aircraft_id', 'kind', 'title', 'image_url', 'is_main', 'visible_to_client', 'sort_order',
                    ])->where('visible_to_client', true)->whereNotNull('image_url')
                        ->orderByDesc('is_main')->orderBy('sort_order')->orderBy('id'),
                ])->orderBy('id')->get()
            : collect();

        // Only query for reusable TEST rows when the traceability column exists.
        $reusable = $generatorSchemaAvailable
            ? Aeronave::query()->where('provider_id', $providerId)
                ->where('is_empty_leg_test', true)->whereNotNull('test_source_aircraft_id')
                ->where('status', 'inactive')->whereNull('approved_at')
                ->whereDoesntHave('documents')->whereDoesntHave('suscripcionesAeronave')
                ->orderBy('id')->get()
                ->filter(fn (Aeronave $aircraft) => $this->eligibility->isSafeSyntheticTestAircraft($aircraft))
                ->keyBy('test_source_aircraft_id')
            : collect();

        $scopes = $this->authorization->providerAllowedScopes($providerId);
        $sourceRows = $sourceAircraft->map(function (Aeronave $source) use ($reusable): array {
            try {
                $preflight = $this->eligibility->evaluateSyntheticTest(
                    $this->syntheticPreflightCandidate($source),
                    ['passengers' => 1],
                );
            } catch (\Throwable) {
                $preflight = [
                    'eligible' => false,
                    'reason_codes' => ['test_reference_preflight_unavailable'],
                ];
            }
            $eligible = (bool) ($preflight['eligible'] ?? false);
            $synthetic = $reusable->get((int) $source->id);

            return [
                'id' => (int) $source->id,
                'manufacturer' => $source->manufacturer,
                'model' => $source->model,
                'registration' => $source->registration,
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
                'test_reference_eligible' => $eligible,
                'publication_eligibility' => [
                    'state' => 'preflight',
                    'aircraft_preflight_eligible' => $eligible,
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

        $eligibleSourceIds = array_values(array_map(
            static fn (array $aircraft): int => (int) $aircraft['id'],
            array_filter($sourceRows, static fn (array $aircraft): bool => $aircraft['test_reference_eligible']),
        ));
        $generatorReasons = [];
        if (! $enabled) $generatorReasons[] = 'empty_leg_test_auto_inventory_disabled';
        if (! $generatorSchemaAvailable) $generatorReasons[] = 'empty_leg_test_schema_unavailable';
        if ($sourceRows === []) {
            $generatorReasons[] = $sourceQueryAvailable
                ? 'empty_leg_test_source_aircraft_unavailable'
                : 'empty_leg_test_source_aircraft_schema_unavailable';
        } elseif ($eligibleSourceIds === []) {
            $generatorReasons[] = 'empty_leg_test_no_eligible_source_aircraft';
        }
        $generatorAvailable = $enabled && $generatorSchemaAvailable && $eligibleSourceIds !== [];

        // Financial readiness is diagnostic only; it cannot fail or empty the fleet read.
        $financial = [
            'status' => 'unavailable',
            'stripe_mode' => 'test',
            'product_configuration' => [
                'product' => 'empty_legs',
                'bookings_enabled' => (bool) config('empty_legs.bookings_enabled'),
                'payments_enabled' => (bool) config('empty_legs.payments_enabled'),
                'mode_payments_enabled' => (bool) config('empty_legs.test_payments_enabled'),
            ],
            'credentials_compatible' => false,
            'webhook_configured' => false,
            'connectivity_verified' => false,
            'connectivity_check_performed' => false,
            'payments_available' => false,
            'unavailable_reasons' => ['empty_legs_financial_status_unavailable'],
        ];
        try {
            $global = $this->financialEnvironment->status();
            $stripe = $global['configuration']['stripe_test'] ?? [];
            $financialReasons = $this->payments->readinessReasons('test');
            $testReasons = array_values(array_diff($global['unavailable_reasons']['test'] ?? [], [
                'charter_test_payments_disabled',
            ]));
            $financial = [
                'status' => 'available',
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
                'payments_available' => (bool) ($global['availability']['stripe_test']['empty_legs'] ?? false)
                    && $financialReasons === [],
                'unavailable_reasons' => array_values(array_unique([...$testReasons, ...$financialReasons])),
            ];
        } catch (\Throwable) {
            // Keep the available source fleet and report financial state as unavailable.
        }

        return [
            'provider_id' => $providerId,
            'provider_authorized_scope' => count($scopes['allowed_scopes']) > 1 ? 'both' : 'test',
            'provider_authorized_scopes' => $scopes['allowed_scopes'],
            'source_aircraft_available' => $sourceQueryAvailable,
            'source_aircraft_status' => ! $sourceQueryAvailable ? 'unavailable' : ($sourceRows === [] ? 'empty' : 'available'),
            'source_aircraft_count' => count($sourceRows),
            'source_aircraft' => $sourceRows,
            'test_reference_aircraft_ids' => $eligibleSourceIds,
            'feature_enabled' => $enabled,
            'traceability_schema_available' => $traceabilityAvailable,
            'generator_schema_available' => $generatorSchemaAvailable,
            'generator_available' => $generatorAvailable,
            'generation_unavailable_reasons' => array_values(array_unique($generatorReasons)),
            // Backward-compatible alias; these reasons describe creation, not fleet visibility.
            'unavailable_reasons' => array_values(array_unique($generatorReasons)),
            'financial_environment' => $financial,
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
