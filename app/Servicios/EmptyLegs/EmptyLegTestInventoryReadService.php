<?php

namespace App\Servicios\EmptyLegs;

use App\Modelos\Aeronave;
use App\Servicios\Administracion\FinancialEnvironmentService;
use App\Servicios\Aeronaves\AircraftEligibilityService;
use Illuminate\Support\Facades\Schema;

/** Read-only TEST template and financial readiness contract for one authorized provider. */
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
            && Schema::hasTable('idempotency_keys') && Schema::hasTable('audit_logs');
        $templates = (array) config('empty_legs.test_aircraft_templates', []);
        $references = [];

        foreach ($templates as $code => $template) {
            $aircraft = $schemaReady ? Aeronave::query()->where('provider_id', $providerId)
                ->where('is_empty_leg_test', true)
                ->where('model', $template['model'] ?? '')
                ->where('category', $template['category'] ?? '')
                ->where('capacity', '>=', (int) ($template['capacity'] ?? PHP_INT_MAX))
                ->where('range_km', '>=', (int) ($template['range_km'] ?? PHP_INT_MAX))
                ->where('status', 'inactive')->whereNull('approved_at')
                ->whereDoesntHave('documents')->whereDoesntHave('suscripcionesAeronave')
                ->orderBy('id')->get() : collect();
            $aircraft = $aircraft->filter(fn (Aeronave $item) => $this->eligibility->isSafeSyntheticTestAircraft($item));

            $references[] = [
                'code' => (string) $code,
                'name' => (string) ($template['model'] ?? $code),
                'category' => (string) ($template['category'] ?? ''),
                'capacity' => (int) ($template['capacity'] ?? 0),
                'reusable_aircraft' => $aircraft->map(fn (Aeronave $item) => [
                    'id' => (int) $item->id,
                    'category' => (string) $item->category,
                    'capacity' => (int) $item->capacity,
                ])->values()->all(),
            ];
        }

        $global = $this->financialEnvironment->status();
        $stripe = $global['configuration']['stripe_test'] ?? [];
        $financialReasons = $this->payments->readinessReasons('test');
        $paymentsAvailable = (bool) ($global['availability']['stripe_test']['empty_legs'] ?? false)
            && $financialReasons === [];
        $unavailableReasons = [];
        if (! $enabled) $unavailableReasons[] = 'empty_leg_test_auto_inventory_disabled';
        if (! $schemaReady) $unavailableReasons[] = 'empty_leg_test_schema_unavailable';
        if ($references === []) $unavailableReasons[] = 'empty_leg_test_templates_unavailable';

        return [
            'provider_authorized_scope' => 'test',
            'feature_enabled' => $enabled,
            'generator_available' => $enabled && $schemaReady && $references !== [],
            'references' => $references,
            'unavailable_reasons' => $unavailableReasons,
            'financial_environment' => [
                'stripe_mode' => 'test',
                'payments_enabled' => (bool) config('empty_legs.payments_enabled'),
                'mode_payments_enabled' => (bool) config('empty_legs.test_payments_enabled'),
                'credentials_compatible' => (bool) ($stripe['credentials_compatible'] ?? false),
                'webhook_configured' => (bool) ($stripe['webhook_configured'] ?? false),
                'connectivity_verified' => false,
                'connectivity_check_performed' => false,
                'payments_available' => $paymentsAvailable,
                'unavailable_reasons' => array_values(array_unique([
                    ...($global['unavailable_reasons']['test'] ?? []), ...$financialReasons,
                ])),
            ],
        ];
    }
}
