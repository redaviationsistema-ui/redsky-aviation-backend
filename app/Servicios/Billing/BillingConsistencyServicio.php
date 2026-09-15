<?php

namespace App\Servicios\Billing;

use App\Modelos\AccessPayment;
use App\Modelos\Usuario;
use Carbon\Carbon;

class BillingConsistencyServicio
{
    public function checkUser(Usuario $user, ?AccessPayment $latestPayment = null): array
    {
        $payment = $latestPayment ?? AccessPayment::query()
            ->where('user_id', $user->id)
            ->with('billingPlan:id,code,name,status,is_active')
            ->latest('id')
            ->first();

        $issues = [];
        $warnings = [];
        $gatewayResponse = is_array($payment?->gateway_response) ? $payment->gateway_response : [];
        $subscription = is_array($gatewayResponse['subscription'] ?? null) ? $gatewayResponse['subscription'] : [];
        $pendingChange = is_array($subscription['pending_plan_change'] ?? null)
            ? $subscription['pending_plan_change']
            : null;
        $expiresAt = $user->access_expires_at ? Carbon::parse($user->access_expires_at)->endOfDay() : null;

        if ((bool) $user->has_paid_access && $expiresAt && $expiresAt->isPast()) {
            $issues[] = [
                'code' => 'paid_access_expired',
                'message' => 'El usuario mantiene has_paid_access=true con access_expires_at vencido.',
            ];
        }

        if (($subscription['status'] ?? '') === 'active' && $user->access_status === 'expired') {
            $issues[] = [
                'code' => 'subscription_active_user_expired',
                'message' => 'Stripe local indica suscripcion activa pero el usuario esta expirado.',
            ];
        }

        if ($payment && $payment->status === 'paid' && trim((string) $payment->provider_invoice_id) === '') {
            $warnings[] = [
                'code' => 'paid_payment_without_invoice',
                'message' => 'AccessPayment pagado sin provider_invoice_id; puede ser legacy o requiere conciliacion.',
            ];
        }

        if (($pendingChange['status'] ?? '') === 'scheduled' && ($subscription['cancel_at_period_end'] ?? null) !== true) {
            $issues[] = [
                'code' => 'scheduled_plan_change_without_period_cancel',
                'message' => 'Cambio de plan programado sin cancel_at_period_end=true.',
            ];
        }

        if (($pendingChange['status'] ?? '') === 'scheduled') {
            $periodEnd = $subscription['current_period_end'] ?? $payment?->billing_period_end ?? null;
            if ($periodEnd && Carbon::parse($periodEnd)->endOfDay()->isPast()) {
                $issues[] = [
                    'code' => 'scheduled_plan_change_after_period_end',
                    'message' => 'Cambio de plan sigue scheduled aunque el periodo ya termino.',
                ];
            }
        }

        if (($pendingChange['status'] ?? '') === 'ready_for_checkout') {
            $targetPlanId = (int) ($pendingChange['billing_plan_id'] ?? 0);
            if ($targetPlanId <= 0) {
                $issues[] = [
                    'code' => 'ready_plan_change_without_target',
                    'message' => 'Cambio listo para checkout sin billing_plan_id destino.',
                ];
            }

            $hasNewTargetPayment = $targetPlanId > 0 && AccessPayment::query()
                ->where('user_id', $user->id)
                ->where('billing_plan_id', $targetPlanId)
                ->where('status', 'paid')
                ->where('id', '>', (int) ($payment?->id ?? 0))
                ->exists();

            if ($hasNewTargetPayment) {
                $warnings[] = [
                    'code' => 'ready_plan_change_with_paid_target',
                    'message' => 'Ya existe un pago nuevo del plan destino; el cambio puede marcarse completed.',
                ];
            }
        }

        return [
            'ok' => empty($issues),
            'issues' => $issues,
            'warnings' => $warnings,
        ];
    }

    public function markCompletedPendingPlanChangeIfPaid(Usuario $user, AccessPayment $paidPayment): bool
    {
        $previousPayments = AccessPayment::query()
            ->where('user_id', $user->id)
            ->where('id', '<>', $paidPayment->id)
            ->latest('id')
            ->limit(10)
            ->get();

        foreach ($previousPayments as $payment) {
            $gatewayResponse = is_array($payment->gateway_response) ? $payment->gateway_response : [];
            $subscription = is_array($gatewayResponse['subscription'] ?? null) ? $gatewayResponse['subscription'] : [];
            $pendingChange = is_array($subscription['pending_plan_change'] ?? null)
                ? $subscription['pending_plan_change']
                : null;

            if (($pendingChange['status'] ?? '') !== 'ready_for_checkout') {
                continue;
            }

            if ((int) ($pendingChange['billing_plan_id'] ?? 0) !== (int) $paidPayment->billing_plan_id) {
                continue;
            }

            $pendingChange['status'] = 'completed';
            $pendingChange['completed_at'] = now()->toIso8601String();
            $pendingChange['completed_access_payment_id'] = $paidPayment->id;
            $subscription['pending_plan_change'] = $pendingChange;
            $gatewayResponse['subscription'] = $subscription;
            $payment->update(['gateway_response' => $gatewayResponse]);

            return true;
        }

        return false;
    }
}
