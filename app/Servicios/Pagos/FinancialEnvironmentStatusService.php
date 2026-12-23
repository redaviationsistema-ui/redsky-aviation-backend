<?php

namespace App\Servicios\Pagos;

/** Read-only, server-derived summary of the financial environment. */
class FinancialEnvironmentStatusService
{
    /** @return array<string, mixed> */
    public function status(): array
    {
        $environment = (string) config('financial_environment.environment', '');
        $environmentValid = in_array($environment, ['demo', 'live'], true);
        $mode = $environment === 'demo' ? 'test' : ($environment === 'live' ? 'live' : null);
        $reasons = [];

        if (! $environmentValid) {
            $reasons[] = 'financial_environment_invalid';
        }

        $database = $this->databaseStatus($environment);
        if (! $database['ready']) {
            $reasons = [...$reasons, ...$database['reasons']];
        }

        $stripe = $this->stripeStatus($mode);
        if (! $stripe['configured']) {
            $reasons = [...$reasons, ...$stripe['reasons']];
        }

        $queueIsolated = $environment !== 'demo' || config('queue.default') === 'sync';
        $notificationsIsolated = $environment !== 'demo'
            || (config('mail.default') === 'array' && config('broadcasting.default') === 'null');
        // Keep false until the completed policy is verified end-to-end on a separate DEMO database, including webhook and refund paths.
        $automaticDemoPayments = false;
        if (! $queueIsolated) $reasons[] = 'demo_queue_isolation_unverified';
        if (! $notificationsIsolated) $reasons[] = 'demo_notification_isolation_unverified';
        if ($environment === 'demo' && ! $automaticDemoPayments) $reasons[] = 'demo_automatic_payment_policy_not_enabled';

        $demoFlowReady = $environment === 'demo' && $database['ready'] && $stripe['configured']
            && $queueIsolated && $notificationsIsolated && $automaticDemoPayments;

        $charter = $environmentValid && $database['ready'] && (bool) config('financial_environment.charter_enabled') && $stripe['configured'];
        $emptyLegs = $environmentValid && $database['ready'] && (bool) config('financial_environment.empty_legs_enabled') && $stripe['configured'];
        if (! (bool) config('financial_environment.charter_enabled')) $reasons[] = 'charter_disabled_by_configuration';
        if (! (bool) config('financial_environment.empty_legs_enabled')) $reasons[] = 'empty_legs_disabled_by_configuration';

        $charterPaymentsAvailable = $charter && (bool) config('charter_payments.'.($mode === 'test' ? 'test' : 'live').'_payments_enabled')
            && ($environment !== 'demo' || $demoFlowReady);
        $emptyLegPaymentsAvailable = $emptyLegs && (bool) config('empty_legs.'.($mode === 'test' ? 'test' : 'live').'_payments_enabled')
            && ($environment !== 'demo' || $demoFlowReady);

        return [
            'environment' => $environmentValid ? $environment : 'unknown',
            'stripe_mode_allowed' => $mode,
            'products' => ['charter' => $charter, 'empty_legs' => $emptyLegs],
            'availability' => [
                'charter_payments' => $charterPaymentsAvailable,
                'empty_legs_payments' => $emptyLegPaymentsAvailable,
            ],
            'configuration' => [
                'credentials_compatible' => $stripe['configured'],
                'webhook_configured' => $stripe['webhook_configured'],
                'database_identity_ready' => $database['ready'],
                'demo_database_isolated' => $environment === 'demo' && $database['ready'],
                'operational' => $environmentValid && $database['ready'] && $stripe['configured']
                    && ($environment !== 'demo' || $demoFlowReady),
                'queue_isolated' => $queueIsolated,
                'notifications_isolated' => $notificationsIsolated,
                'docusign_blocked' => $environment === 'demo',
                'demo_autonomous_payments_ready' => $demoFlowReady,
            ],
            'restrictions' => [
                'mode_is_server_selected' => true,
                'existing_reservation_modes_are_unchanged' => true,
                'demo_requires_separate_database' => $environment === 'demo',
            ],
            'unavailable_reasons' => array_values(array_unique($reasons)),
        ];
    }

    /** @return array{ready:bool,reasons:array<int,string>} */
    private function databaseStatus(string $environment): array
    {
        if ($environment === 'live') return ['ready' => true, 'reasons' => []];
        if ($environment !== 'demo') return ['ready' => false, 'reasons' => ['database_environment_unknown']];

        $identity = app(FinancialEnvironmentIdentityResolver::class)->demoIdentity();
        return ['ready' => $identity['verified'], 'reasons' => $identity['reasons']];
    }

    /** @return array{configured:bool,webhook_configured:bool,reasons:array<int,string>} */
    private function stripeStatus(?string $mode): array
    {
        if ($mode === null) return ['configured' => false, 'webhook_configured' => false, 'reasons' => ['stripe_mode_unavailable']];
        $test = $mode === 'test';
        $secret = trim((string) config($test ? 'services.stripe.test_secret' : 'services.stripe.secret'));
        $publishable = trim((string) config($test ? 'services.stripe.test_publishable' : 'services.stripe.publishable'));
        $webhook = trim((string) config($test ? 'services.stripe.test_webhook_secret' : 'services.stripe.webhook_secret'));
        $webhookMode = strtolower(trim((string) config($test ? 'services.stripe.test_webhook_secret_mode' : 'services.stripe.webhook_secret_mode')));
        $secretPrefixes = $test ? ['sk_test_'] : ['sk_live_', 'rk_live_'];
        $publishablePrefix = $test ? 'pk_test_' : 'pk_live_';
        $secretValid = collect($secretPrefixes)->contains(fn (string $prefix): bool => str_starts_with($secret, $prefix));
        $publishableValid = str_starts_with($publishable, $publishablePrefix);
        $webhookReady = $webhook !== '' && $webhookMode === $mode;
        $reasons = [];
        if (! $secretValid) $reasons[] = 'stripe_secret_key_mode_mismatch';
        if (! $publishableValid) $reasons[] = 'stripe_publishable_key_mode_mismatch';
        if (! $webhookReady) $reasons[] = 'stripe_webhook_mode_mismatch';

        return ['configured' => $secretValid && $publishableValid && $webhookReady,
            'webhook_configured' => $webhookReady, 'reasons' => $reasons];
    }
}
