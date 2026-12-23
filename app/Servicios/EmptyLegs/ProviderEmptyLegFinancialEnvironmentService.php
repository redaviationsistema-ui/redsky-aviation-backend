<?php

namespace App\Servicios\EmptyLegs;

use App\Modelos\Aeronave;
use App\Servicios\Administracion\FinancialEnvironmentService;

/** Read-only financial scope summary for an authenticated provider's own aircraft. */
class ProviderEmptyLegFinancialEnvironmentService
{
    public function __construct(
        private readonly EmptyLegTestAuthorization $testAuthorization,
        private readonly EmptyLegService $emptyLegs,
        private readonly EmptyLegPaymentService $payments,
        private readonly FinancialEnvironmentService $financialEnvironment,
    ) {}

    /** @return array<string, mixed> */
    public function forAircraft(int $providerId, Aeronave $aircraft): array
    {
        abort_unless((int) $aircraft->provider_id === $providerId, 404);

        $isTestAircraft = (bool) $aircraft->is_empty_leg_test;
        $providerHasTestClassification = $this->testAuthorization->providerHasTestClassification($providerId);
        $providerTestAuthorized = $this->testAuthorization->providerAuthorized($providerId);
        $providerScope = ! $providerHasTestClassification
            ? 'live'
            : ($providerTestAuthorized ? 'test' : 'test_revoked');
        $scopeCompatible = $isTestAircraft
            ? ($providerHasTestClassification && $providerTestAuthorized)
            : ! $providerHasTestClassification;
        $stripeMode = $isTestAircraft
            ? ($scopeCompatible ? 'test' : null)
            : 'live';

        $scopeReasons = [];
        if ($isTestAircraft && ! $providerHasTestClassification) {
            $scopeReasons[] = 'test_aircraft_provider_not_classified';
        } elseif ($isTestAircraft && ! $providerTestAuthorized) {
            $scopeReasons[] = 'test_provider_authorization_inactive';
        } elseif (! $isTestAircraft && $providerHasTestClassification) {
            $scopeReasons[] = 'provider_test_scope_aircraft_scope_mismatch';
        }

        $globalFinancialStatus = $this->financialEnvironment->status();
        $modeReasons = $stripeMode === null ? [] : $this->payments->readinessReasons($stripeMode);
        $modeKey = $stripeMode === null ? null : 'stripe_'.$stripeMode;
        $productModeAvailable = $modeKey !== null
            && (bool) ($globalFinancialStatus['availability'][$modeKey]['empty_legs'] ?? false);
        if ($stripeMode !== null && ! $productModeAvailable) {
            $modeReasons[] = 'empty_legs_financial_environment_unavailable';
        }
        $modeReasons = array_values(array_unique($modeReasons));
        $unavailableReasons = array_values(array_unique([...$scopeReasons, ...$modeReasons]));
        $stripeStatus = $stripeMode === null
            ? null
            : ($globalFinancialStatus['configuration']['stripe_'.$stripeMode] ?? null);
        $productPaymentsEnabled = (bool) config('empty_legs.payments_enabled');
        $modePaymentsEnabled = $stripeMode !== null
            && (bool) config('empty_legs.'.($stripeMode === 'test' ? 'test' : 'live').'_payments_enabled');
        $preflight = $this->emptyLegs->aircraftPublicationPreflight($aircraft);

        return [
            'aircraft_id' => (int) $aircraft->id,
            'aircraft_scope' => $isTestAircraft ? 'test' : 'live',
            'aircraft_scope_source' => 'aircraft.is_empty_leg_test',
            'provider_authorized_scope' => $providerScope,
            'provider_test_authorized' => $providerTestAuthorized,
            'scope_compatible' => $scopeCompatible,
            'stripe_mode' => $stripeMode,
            'product_configuration' => [
                'product' => 'empty_legs',
                'bookings_enabled' => (bool) config('empty_legs.bookings_enabled'),
                'payments_enabled' => $productPaymentsEnabled,
                'mode_payments_enabled' => $modePaymentsEnabled,
            ],
            'publication_eligibility' => [
                'state' => 'preflight',
                'aircraft_preflight_eligible' => (bool) ($preflight['eligible'] ?? false),
                'reason_codes' => $preflight['reason_codes'] ?? [],
                'final_route_and_schedule_validation_required' => true,
            ],
            'payments_available' => $scopeCompatible && $productModeAvailable && $unavailableReasons === [],
            'stripe' => [
                'credentials_compatible' => (bool) ($stripeStatus['credentials_compatible'] ?? false)
                    && ! in_array('stripe_'.$stripeMode.'_secret_required', $modeReasons, true)
                    && ! in_array('stripe_'.$stripeMode.'_publishable_key_required', $modeReasons, true),
                'webhook_configured' => (bool) ($stripeStatus['webhook_configured'] ?? false)
                    && ! in_array('stripe_webhook_secret_required', $modeReasons, true)
                    && ! in_array('stripe_webhook_mode_mismatch', $modeReasons, true),
                'connectivity_verified' => false,
                'connectivity_check_performed' => false,
            ],
            'unavailable_reasons' => $unavailableReasons,
        ];
    }
}
