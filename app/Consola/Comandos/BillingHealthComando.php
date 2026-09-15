<?php

namespace App\Consola\Comandos;

use App\Modelos\AccessPayment;
use App\Modelos\Usuario;
use App\Servicios\Billing\BillingConsistencyServicio;
use Illuminate\Console\Command;

class BillingHealthComando extends Command
{
    protected $signature = 'billing:health {--batch=100 : Usuarios por lote}';

    protected $description = 'Resume salud local del billing de acceso comercial.';

    public function handle(BillingConsistencyServicio $consistency): int
    {
        $summary = [
            'users_checked' => 0,
            'billing_ok' => 0,
            'requires_reconcile' => 0,
            'past_due' => 0,
            'pending_checkout' => 0,
            'pending_plan_change' => 0,
            'inconsistent' => 0,
        ];

        Usuario::query()
            ->where(function ($query) {
                $query->whereNotNull('provider_subscription_id')
                    ->orWhere('has_paid_access', true)
                    ->orWhereIn('access_status', ['payment_pending', 'past_due', 'expired', 'suspended']);
            })
            ->orderBy('id')
            ->chunkById(max(1, (int) $this->option('batch')), function ($users) use (&$summary, $consistency) {
                $payments = AccessPayment::query()
                    ->whereIn('user_id', $users->pluck('id'))
                    ->latest('id')
                    ->get()
                    ->groupBy('user_id');

                foreach ($users as $user) {
                    $payment = $payments->get($user->id)?->first();
                    $check = $consistency->checkUser($user, $payment);
                    $gatewayResponse = is_array($payment?->gateway_response) ? $payment->gateway_response : [];
                    $subscription = is_array($gatewayResponse['subscription'] ?? null) ? $gatewayResponse['subscription'] : [];

                    $summary['users_checked']++;
                    $summary[$check['ok'] ? 'billing_ok' : 'requires_reconcile']++;
                    if (! $check['ok']) {
                        $summary['inconsistent']++;
                    }
                    if ($user->access_status === 'past_due') {
                        $summary['past_due']++;
                    }
                    if (in_array((string) $payment?->status, ['pending', 'processing', 'payment_pending'], true)) {
                        $summary['pending_checkout']++;
                    }
                    if (is_array($subscription['pending_plan_change'] ?? null)) {
                        $summary['pending_plan_change']++;
                    }
                }
            });

        foreach ($summary as $key => $value) {
            $this->line($key.': '.$value);
        }

        return self::SUCCESS;
    }
}
