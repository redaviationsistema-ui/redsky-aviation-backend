<?php

namespace App\Consola\Comandos;

use App\Modelos\AccessPayment;
use App\Modelos\Usuario;
use App\Servicios\Billing\BillingConsistencyServicio;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class BillingReconcileComando extends Command
{
    protected $signature = 'billing:reconcile {--dry-run : Solo reporta diferencias} {--apply : Aplica correcciones locales seguras} {--batch=50 : Usuarios por lote}';

    protected $description = 'Revisa y reconcilia estados locales seguros del billing de acceso comercial.';

    public function handle(BillingConsistencyServicio $consistency): int
    {
        $apply = (bool) $this->option('apply');
        $dryRun = ! $apply || (bool) $this->option('dry-run');
        $summary = [
            'users_checked' => 0,
            'issues' => 0,
            'warnings' => 0,
            'safe_fixes' => 0,
            'failures' => 0,
            'dry_run' => $dryRun ? 1 : 0,
        ];

        Usuario::query()
            ->where(function ($query) {
                $query->whereNotNull('provider_subscription_id')
                    ->orWhere('has_paid_access', true)
                    ->orWhereIn('access_status', ['payment_pending', 'past_due', 'expired', 'suspended']);
            })
            ->orderBy('id')
            ->chunkById(max(1, (int) $this->option('batch')), function ($users) use (&$summary, $consistency, $dryRun) {
                $payments = AccessPayment::query()
                    ->whereIn('user_id', $users->pluck('id'))
                    ->latest('id')
                    ->get()
                    ->groupBy('user_id');

                foreach ($users as $user) {
                    try {
                        $payment = $payments->get($user->id)?->first();
                        $check = $consistency->checkUser($user, $payment);
                        $summary['users_checked']++;
                        $summary['issues'] += count($check['issues']);
                        $summary['warnings'] += count($check['warnings']);

                        if (! $dryRun && $payment && $payment->status === 'paid') {
                            if ($consistency->markCompletedPendingPlanChangeIfPaid($user, $payment)) {
                                $summary['safe_fixes']++;
                            }
                        }
                    } catch (\Throwable $exception) {
                        $summary['failures']++;
                        Log::warning('billing_reconcile_failed', [
                            'user_id' => $user->id,
                            'message' => $exception->getMessage(),
                        ]);
                    }
                }
            });

        foreach ($summary as $key => $value) {
            $this->line($key.': '.$value);
        }

        return $summary['failures'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
