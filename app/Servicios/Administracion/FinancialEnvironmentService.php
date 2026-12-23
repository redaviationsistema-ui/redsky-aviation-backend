<?php

namespace App\Servicios\Administracion;

use App\Servicios\EmptyLegs\EmptyLegPaymentService;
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
        $reasons = [];
        foreach (['test' => $test, 'live' => $live] as $mode => $state) {
            if (! $state['credentials_compatible']) $reasons[] = "stripe_{$mode}_credentials_incompatible";
            if (! $state['webhook_configured']) $reasons[] = "stripe_{$mode}_webhook_unconfigured_or_mode_mismatch";
        }
        $pg = DB::getDriverName() === 'pgsql';
        $environment = app()->environment('production') ? 'live' : ($test['credentials_compatible'] ? 'demo' : 'unknown');
        return [
            'environment' => $environment,
            'stripe_mode_allowed' => $environment === 'demo' ? 'test' : ($environment === 'live' ? 'live' : 'unknown'),
            'products' => ['charter' => true, 'empty_legs' => true],
            'availability' => [
                'charter_payments' => (bool) config('charter_payments.payment_writes_enabled') && (bool) config('charter_payments.test_payments_enabled') && $test['credentials_compatible'] && $test['webhook_configured'],
                'empty_legs_payments' => (bool) config('empty_legs.payments_enabled') && (bool) config('empty_legs.test_payments_enabled') && $test['credentials_compatible'] && $test['webhook_configured'],
            ],
            'configuration' => [
                'database_isolated' => $pg && ! app()->environment('production'),
                'credentials_compatible' => $environment === 'demo' ? $test['credentials_compatible'] : $live['credentials_compatible'],
                'webhook_configured' => $environment === 'demo' ? $test['webhook_configured'] : $live['webhook_configured'],
                'operational' => false,
                'stripe_test' => $test,
                'stripe_live' => $live,
            ],
            'unavailable_reasons' => array_values(array_unique($reasons)),
        ];
    }
}
