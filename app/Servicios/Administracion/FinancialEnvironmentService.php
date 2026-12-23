<?php

namespace App\Servicios\Administracion;

use Illuminate\Support\Facades\DB;

class FinancialEnvironmentService
{
    public function status(): array
    {
        $stripe = static function (string $mode): array {
            $prefix = $mode === 'test' ? 'test_' : '';
            $secret = (string) config("services.stripe.{$prefix}secret", '');
            $publishable = (string) config("services.stripe.{$prefix}publishable", '');
            $webhook = (string) config("services.stripe.{$prefix}webhook_secret", '');
            $webhookMode = strtolower(trim((string) config("services.stripe.{$prefix}webhook_secret_mode", '')));
            return [
                'credentials_compatible' => (bool) preg_match('/^(?:sk|rk)_'.preg_quote($mode, '/').'_[A-Za-z0-9]+$/', $secret)
                    && (bool) preg_match('/^pk_'.preg_quote($mode, '/').'_[A-Za-z0-9]+$/', $publishable),
                'webhook_configured' => filled($webhook) && $webhookMode === $mode,
                'connectivity_verified' => false,
            ];
        };
        $test = $stripe('test');
        $live = $stripe('live');
        $reasons = ['test' => [], 'live' => []];
        foreach (['test' => $test, 'live' => $live] as $mode => $state) {
            if (! $state['credentials_compatible']) $reasons[$mode][] = "stripe_{$mode}_credentials_incompatible";
            if (! $state['webhook_configured']) $reasons[$mode][] = "stripe_{$mode}_webhook_unconfigured_or_mode_mismatch";
        }
        $pg = DB::getDriverName() === 'pgsql';
        $modeAvailable = static fn (string $mode, array $state): bool => $state['credentials_compatible'] && $state['webhook_configured'];
        $testBaseAvailable = $modeAvailable('test', $test) && $pg;
        $liveBaseAvailable = $modeAvailable('live', $live) && $pg;
        if (config('financial_environment.environment') === 'demo') {
            $demoStatus = app(\App\Servicios\Pagos\FinancialEnvironmentStatusService::class)->status();
            $demoReady = (bool) ($demoStatus['configuration']['demo_autonomous_payments_ready'] ?? false);
            if (! $demoReady) {
                $testBaseAvailable = false;
                $reasons['test'][] = 'demo_autonomous_payment_environment_not_verified';
                $reasons['test'] = [...$reasons['test'], ...($demoStatus['unavailable_reasons'] ?? [])];
            }
        }
        foreach (['test' => $testBaseAvailable, 'live' => $liveBaseAvailable] as $mode => $available) {
            if (! $pg) $reasons[$mode][] = 'postgresql_required';
            if (! $available) continue;
            if ($mode === 'test') {
                if (! config('empty_legs.payments_enabled') || ! config('empty_legs.test_payments_enabled')) $reasons[$mode][] = 'empty_legs_test_payments_disabled';
                if (! config('charter_payments.test_payments_enabled') || ! config('charter_payments.payment_writes_enabled')) $reasons[$mode][] = 'charter_test_payments_disabled';
            } else {
                if (! config('empty_legs.payments_enabled') || ! config('empty_legs.live_payments_enabled')) $reasons[$mode][] = 'empty_legs_live_payments_disabled';
                if (! config('charter_payments.live_payments_enabled') || ! config('charter_payments.payment_writes_enabled')) $reasons[$mode][] = 'charter_live_payments_disabled';
            }
        }
        return [
            // There is one backend. TEST and LIVE are isolated per persisted booking/reservation.
            'environment' => app()->environment('production') ? 'live' : 'unknown',
            'stripe_mode_allowed' => 'per_booking',
            'products' => ['charter' => true, 'empty_legs' => true],
            'availability' => [
                'stripe_test' => ['configured' => $testBaseAvailable, 'empty_legs' => $testBaseAvailable && (bool) config('empty_legs.payments_enabled') && (bool) config('empty_legs.test_payments_enabled'), 'charter' => $testBaseAvailable && (bool) config('charter_payments.payment_writes_enabled') && (bool) config('charter_payments.test_payments_enabled')],
                'stripe_live' => ['configured' => $liveBaseAvailable, 'empty_legs' => $liveBaseAvailable && (bool) config('empty_legs.payments_enabled') && (bool) config('empty_legs.live_payments_enabled'), 'charter' => $liveBaseAvailable && (bool) config('charter_payments.payment_writes_enabled') && (bool) config('charter_payments.live_payments_enabled')],
            ],
            'configuration' => [
                'database_driver' => DB::getDriverName(),
                'test_live_isolated_by_persisted_reservation_scope' => true,
                'operational' => false,
                'stripe_test' => $test,
                'stripe_live' => $live,
            ],
            'unavailable_reasons' => $reasons,
        ];
    }
}
