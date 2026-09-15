<?php

namespace App\Servicios\Billing;

use App\Modelos\Plan;
use Illuminate\Database\Eloquent\Builder;

class BillingPlanServicio
{
    public const CLIENT_ACCESS_CODE = 'client_access_one_time';
    public const PROVIDER_AIRCRAFT_MONTHLY_CODE = 'provider_aircraft_monthly';
    private const CLIENT_ACCESS_BILLING_TYPES = ['recurring_access', 'one_time', 'client_access'];
    private const CLIENT_ACCESS_CYCLES = ['monthly', 'yearly'];

    public function activeQuery(): Builder
    {
        return Plan::query()->where(function (Builder $query) {
            $query->where('status', 'active')->orWhere('is_active', true);
        });
    }

    public function findActiveByCode(string $code): ?Plan
    {
        return $this->activeQuery()->where('code', $code)->first();
    }

    public function clientAccessQuery(): Builder
    {
        return Plan::query()
            ->where(function (Builder $query) {
                $query->where('user_type', 'client')
                    ->orWhere('role_target', 'client');
            })
            ->whereIn('billing_type', self::CLIENT_ACCESS_BILLING_TYPES);
    }

    public function activeClientAccessQuery(): Builder
    {
        return $this->clientAccessQuery()
            ->where('status', 'active')
            ->where('is_active', true);
    }

    public function findById(int $id): ?Plan
    {
        if ($id <= 0) {
            return null;
        }

        return Plan::query()->whereKey($id)->first();
    }

    public function findByCode(string $code): ?Plan
    {
        $normalizedCode = trim($code);
        if ($normalizedCode === '') {
            return null;
        }

        return Plan::query()->where('code', $normalizedCode)->first();
    }

    public function resolvePlanForCheckout(?int $billingPlanId = null, ?string $planCode = null): Plan
    {
        $planById = $billingPlanId ? $this->findById($billingPlanId) : null;
        $planByCode = $planCode ? $this->findByCode($planCode) : null;

        abort_if($billingPlanId && ! $planById, 404, 'No encontramos el plan solicitado.');
        abort_if($planCode && ! $planByCode, 404, 'No encontramos el plan solicitado.');
        abort_if($planById && $planByCode && (int) $planById->id !== (int) $planByCode->id, 422, 'El ID y codigo del plan no corresponden al mismo registro.');

        $plan = $planById ?? $planByCode ?? $this->findActiveByCode(self::CLIENT_ACCESS_CODE);

        abort_if(! $plan, 404, 'No encontramos el plan de acceso cliente.');
        abort_if(! $this->isActive($plan), 422, 'El plan solicitado no esta activo.');
        abort_if(! $this->isClientAccessPlan($plan), 422, 'El plan solicitado no corresponde al acceso comercial.');
        abort_if($this->amountForPlan($plan) <= 0, 422, 'El plan de acceso cliente no tiene un monto valido.');
        abort_if(trim((string) $plan->currency) === '', 422, 'El plan de acceso cliente no tiene moneda configurada.');
        abort_if(! in_array($this->billingCycleForPlan($plan), self::CLIENT_ACCESS_CYCLES, true), 422, 'El ciclo de facturacion del plan no esta soportado.');

        return $plan;
    }

    public function amountForPlan(Plan $plan): float
    {
        return round((float) ($plan->amount ?: ($plan->price_monthly ?: $plan->price ?: 0)), 2);
    }

    public function billingCycleForPlan(Plan $plan): string
    {
        return strtolower(trim((string) ($plan->billing_cycle ?: $plan->interval_type ?: 'monthly')));
    }

    private function isActive(Plan $plan): bool
    {
        $status = strtolower(trim((string) $plan->status));
        $statusAllowsCheckout = $status === '' || $status === 'active';
        $flagAllowsCheckout = $plan->is_active === null || (bool) $plan->is_active;

        return $statusAllowsCheckout && $flagAllowsCheckout;
    }

    private function isClientAccessPlan(Plan $plan): bool
    {
        $role = strtolower(trim((string) ($plan->user_type ?: $plan->role_target)));
        $billingType = strtolower(trim((string) $plan->billing_type));

        return $role === 'client' && in_array($billingType, self::CLIENT_ACCESS_BILLING_TYPES, true);
    }

    public function serialize(Plan $plan): array
    {
        $amount = $this->amountForPlan($plan);

        return [
            'id' => $plan->id,
            'code' => $plan->code,
            'name' => $plan->name,
            'description' => $plan->description,
            'user_type' => $plan->user_type ?: $plan->role_target,
            'billing_type' => $plan->billing_type,
            'amount' => round($amount, 2),
            'currency' => $plan->currency ?: 'USD',
            'interval_type' => $plan->interval_type,
            'billing_cycle' => $plan->billing_cycle,
            'is_active' => (bool) ($plan->is_active ?? ($plan->status === 'active')),
            'stripe_product_id' => $plan->stripe_product_id,
            'stripe_price_id' => $plan->stripe_price_id,
        ];
    }
}
