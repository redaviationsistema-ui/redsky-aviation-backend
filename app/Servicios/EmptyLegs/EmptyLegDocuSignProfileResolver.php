<?php

namespace App\Servicios\EmptyLegs;

use App\Modelos\EmptyLegBooking;
use App\Servicios\Contratos\DocuSignServicio;
use InvalidArgumentException;

/** Selects an Empty Legs DocuSign profile only from persisted booking scope. */
class EmptyLegDocuSignProfileResolver
{
    public function __construct(private readonly DocuSignServicio $base) {}

    public function forBooking(EmptyLegBooking $booking): DocuSignServicio
    {
        return $this->forScope((bool) $booking->is_test ? 'test' : 'live');
    }

    public function isReadyForBooking(EmptyLegBooking $booking): bool
    {
        return $this->unavailableReason($booking) === null;
    }

    public function unavailableReason(EmptyLegBooking $booking): ?string
    {
        $scope = (bool) $booking->is_test ? 'test' : 'live';
        $service = $this->forScope($scope);
        $environmentReady = $scope === 'test' ? $service->estaConfiguradoParaTest() : $service->estaConfiguradoParaLive();
        if (! $environmentReady) return $scope === 'test' ? 'docusign_test_unavailable' : 'docusign_live_unavailable';
        if ($this->webhookSecret($scope) === '') return $scope === 'test' ? 'docusign_test_webhook_unavailable' : 'docusign_live_webhook_unavailable';

        return null;
    }

    public function forScope(string $scope): DocuSignServicio
    {
        if (! in_array($scope, ['test', 'live'], true)) {
            throw new InvalidArgumentException('EMPTY_LEG_DOCUSIGN_SCOPE_INVALID');
        }

        return $this->base->withConfigurationPath('services.empty_leg_docusign.'.$scope);
    }

    public function diagnostics(string $scope): array
    {
        $service = $this->forScope($scope);
        $details = $service->configurationDiagnostics();
        $compatible = $scope === 'test' ? $service->estaConfiguradoParaTest() : $service->estaConfiguradoParaLive();
        $missing = $details['missing'];
        if (! $details['enabled']) $missing[] = 'disabled';
        if (! $details['environment_compatible']) $missing[] = 'environment_mismatch';
        if (! $details['webhook_configured']) $missing[] = 'webhook_secret';

        return [
            'scope' => $scope,
            'enabled' => (bool) $details['enabled'],
            'credentials_complete' => (bool) $details['ok'],
            'environment_compatible' => (bool) $details['environment_compatible'],
            'webhook_configured' => (bool) $details['webhook_configured'],
            // No network request is made by diagnostics; never claim a connection was tested.
            'connectivity' => 'not_checked',
            'available' => $compatible && (bool) $details['webhook_configured'],
            'missing' => array_values(array_unique($missing)),
            'base_path' => (string) $details['base_path'],
            'oauth_base_path' => (string) $details['oauth_base_path'],
        ];
    }

    public function webhookSecret(string $scope): string
    {
        if (! in_array($scope, ['test', 'live'], true)) return '';

        return trim((string) config('services.empty_leg_docusign.'.$scope.'.webhook_secret'));
    }

    public function accountMatchesWebhook(string $scope, array $payload): bool
    {
        $account = data_get($payload, 'data.accountId')
            ?? data_get($payload, 'data.account_id')
            ?? data_get($payload, 'accountId')
            ?? data_get($payload, 'AccountID');
        $configured = trim((string) config('services.empty_leg_docusign.'.$scope.'.account_id'));

        return is_string($account) && $account !== '' && $configured !== '' && hash_equals($configured, $account);
    }
}
