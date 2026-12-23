<?php

namespace App\Servicios\EmptyLegs;

use App\Modelos\Aeronave;
use App\Modelos\EmptyLeg;
use App\Modelos\Proveedor;
use Illuminate\Support\Facades\Schema;

/** Resolves independent commercial and TEST capabilities for one authenticated provider. */
class ProviderEmptyLegCapabilitiesReadService
{
    public function __construct(private readonly EmptyLegTestAuthorization $authorization) {}

    public function forProvider(Proveedor $provider): array
    {
        $scopes = $this->authorization->providerAllowedScopes($provider);
        $testAuthorized = $scopes['test'];
        $testEnabled = (bool) config('empty_legs.test_auto_inventory_enabled');
        $traceabilityAvailable = $this->authorization->traceabilitySchemaReady();
        $generatorSchemaAvailable = $this->authorization->schemaReady()
            && $traceabilityAvailable
            && Schema::hasTable('idempotency_keys')
            && Schema::hasTable('audit_logs');
        $syntheticCount = Aeronave::query()->where('provider_id', $provider->id)->where('is_empty_leg_test', true)->count();
        $commercialCount = Aeronave::query()->where('provider_id', $provider->id)->where('is_empty_leg_test', false)->count();
        $reasons = $scopes['unavailable_reasons'];
        if ($testAuthorized && ! $testEnabled) $reasons['test'][] = 'empty_leg_test_auto_inventory_disabled';
        if ($testAuthorized && ! $generatorSchemaAvailable) $reasons['test'][] = 'empty_leg_test_schema_unavailable';

        return [
            'provider_id' => (int) $provider->id,
            'commercial' => [
                'status' => (string) ($provider->approval_status ?? $provider->status ?? 'unknown'),
                'approved' => (bool) $scopes['live'],
            ],
            'test' => [
                'authorized' => (bool) $testAuthorized,
                'authorization_revoked' => $this->authorization->providerHasTestClassification($provider) && ! $testAuthorized,
                'generator_enabled' => $testEnabled,
                'generator_schema_available' => $generatorSchemaAvailable,
                'generator_available' => $testAuthorized && $testEnabled && $generatorSchemaAvailable && $commercialCount > 0,
            ],
            'allowed_scopes' => $scopes['allowed_scopes'],
            'scope_selection_required' => count($scopes['allowed_scopes']) > 1,
            'inventory' => [
                'commercial_aircraft_count' => (int) $commercialCount,
                'synthetic_test_aircraft_count' => (int) $syntheticCount,
                'commercial_publication_count' => (int) EmptyLeg::query()->where('provider_id', $provider->id)->where('is_test', false)->count(),
                'test_publication_count' => (int) EmptyLeg::query()->where('provider_id', $provider->id)->where('is_test', true)->count(),
            ],
            'unavailable_reasons' => $reasons,
        ];
    }
}
