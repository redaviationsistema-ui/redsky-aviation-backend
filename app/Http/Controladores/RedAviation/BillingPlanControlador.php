<?php

namespace App\Http\Controladores\RedAviation;

use App\Http\Controladores\ControladorBase;
use App\Modelos\Plan;
use App\Servicios\Billing\BillingPlanServicio;
use App\Servicios\Pagos\PaymentFeeCalculationServicio;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class BillingPlanControlador extends ControladorBase
{
    private const ALLOWED_CURRENCIES = ['USD'];
    private const ALLOWED_BILLING_CYCLES = ['monthly', 'yearly'];

    public function __construct(
        private readonly BillingPlanServicio $billingPlanServicio,
        private readonly PaymentFeeCalculationServicio $paymentFeeCalculationServicio,
    ) {
    }

    public function index()
    {
        return $this->ok([
            'plans' => $this->billingPlanServicio->activeQuery()
                ->orderByRaw('coalesce(amount, price_monthly, price, 0) asc')
                ->get()
                ->map(fn (Plan $plan) => $this->billingPlanServicio->serialize($plan))
                ->values(),
        ]);
    }

    public function clientAccess()
    {
        $plan = $this->billingPlanServicio->findActiveByCode(BillingPlanServicio::CLIENT_ACCESS_CODE);
        abort_if(! $plan, 404, 'No encontramos el plan de acceso cliente.');

        return $this->ok([
            'plan' => $this->billingPlanServicio->serialize($plan),
        ]);
    }

    public function providerAircraft()
    {
        $plan = $this->billingPlanServicio->findActiveByCode(BillingPlanServicio::PROVIDER_AIRCRAFT_MONTHLY_CODE);
        abort_if(! $plan, 404, 'No encontramos el plan mensual por aeronave.');

        return $this->ok([
            'plan' => $this->billingPlanServicio->serialize($plan),
        ]);
    }

    public function clientIndex()
    {
        return $this->ok([
            'plans' => $this->billingPlanServicio->activeClientAccessQuery()
                ->orderByRaw("case when code = ? then 0 else 1 end", [BillingPlanServicio::CLIENT_ACCESS_CODE])
                ->orderBy('billing_cycle')
                ->orderBy('name')
                ->get()
                ->filter(fn (Plan $plan) => $this->isClientVisiblePlan($plan))
                ->map(fn (Plan $plan) => $this->serializeClientPlan($plan))
                ->values(),
        ]);
    }

    public function clientPreview(Request $request)
    {
        $data = $request->validate([
            'billing_plan_id' => ['nullable', 'integer', 'min:1'],
            'plan_code' => ['nullable', 'string', 'max:100'],
        ]);

        abort_if(
            empty($data['billing_plan_id']) && empty(trim((string) ($data['plan_code'] ?? ''))),
            422,
            'Selecciona un plan para consultar el resumen.'
        );

        $plan = $this->billingPlanServicio->resolvePlanForCheckout(
            isset($data['billing_plan_id']) ? (int) $data['billing_plan_id'] : null,
            isset($data['plan_code']) ? (string) $data['plan_code'] : null,
        );

        return $this->ok([
            'plan' => $this->billingPlanServicio->serialize($plan),
            'pricing' => $this->clientPricingPreview($plan),
        ]);
    }

    public function update(Request $request, Plan $plan)
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'amount' => ['sometimes', 'numeric', 'min:0'],
            'currency' => ['sometimes', 'string', 'max:10'],
            'interval_type' => ['nullable', 'string', 'max:50'],
            'billing_type' => ['nullable', 'string', 'max:60'],
            'user_type' => ['nullable', 'string', 'max:50'],
            'is_active' => ['sometimes', 'boolean'],
            'status' => ['sometimes', 'in:active,inactive'],
            'stripe_product_id' => ['nullable', 'string', 'max:255'],
            'stripe_price_id' => ['nullable', 'string', 'max:255'],
        ]);

        if (array_key_exists('amount', $data)) {
            $amount = (float) $data['amount'];
            $data['price'] = $amount;
            if (($data['interval_type'] ?? $plan->interval_type) === 'monthly') {
                $data['price_monthly'] = $amount;
            }
            if (($data['interval_type'] ?? $plan->interval_type) === 'yearly') {
                $data['price_yearly'] = $amount;
            }
        }

        if (array_key_exists('is_active', $data) && ! array_key_exists('status', $data)) {
            $data['status'] = $data['is_active'] ? 'active' : 'inactive';
        }

        $plan->update($data);

        return $this->ok([
            'plan' => $this->billingPlanServicio->serialize($plan->fresh()),
        ]);
    }

    public function adminIndex()
    {
        return $this->ok([
            'plans' => $this->billingPlanServicio->clientAccessQuery()
                ->orderBy('billing_type')
                ->orderBy('name')
                ->get()
                ->map(fn (Plan $plan) => $this->serializeAdminPlan($plan))
                ->values(),
        ]);
    }

    public function adminShow(Plan $plan)
    {
        return $this->ok([
            'plan' => $this->serializeAdminPlan($plan),
        ]);
    }

    public function adminStore(Request $request)
    {
        $data = $this->validateAdminPlanPayload($request);

        $plan = DB::transaction(function () use ($data, $request) {
            $plan = Plan::create($this->normalizePlanPayload($data));

            Log::info('admin_billing_plan_created', [
                'admin_user_id' => $request->user()?->id,
                'billing_plan_id' => $plan->id,
                'plan_code' => $plan->code,
                'new_amount' => (float) $plan->amount,
                'new_cycle' => $plan->billing_cycle,
                'timestamp' => now()->toIso8601String(),
            ]);

            return $plan;
        });

        return $this->ok([
            'plan' => $this->serializeAdminPlan($plan->fresh()),
        ], 201);
    }

    public function adminUpdate(Request $request, Plan $plan)
    {
        $data = $this->validateAdminPlanPayload($request, $plan);
        $oldValues = [
            'old_amount' => (float) $plan->amount,
            'old_cycle' => $plan->billing_cycle,
            'old_active' => (bool) $plan->is_active,
        ];

        DB::transaction(function () use ($plan, $data, $request, $oldValues) {
            $plan->update($this->normalizePlanPayload($data, $plan));

            Log::info('admin_billing_plan_updated', [
                'admin_user_id' => $request->user()?->id,
                'billing_plan_id' => $plan->id,
                'plan_code' => $plan->code,
                ...$oldValues,
                'new_amount' => (float) $plan->amount,
                'new_cycle' => $plan->billing_cycle,
                'new_active' => (bool) $plan->is_active,
                'timestamp' => now()->toIso8601String(),
            ]);
        });

        return $this->ok([
            'plan' => $this->serializeAdminPlan($plan->fresh()),
        ]);
    }

    public function adminStatus(Request $request, Plan $plan)
    {
        $data = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);

        $oldActive = (bool) $plan->is_active;

        DB::transaction(function () use ($plan, $data, $request, $oldActive) {
            $plan->update([
                'is_active' => (bool) $data['is_active'],
                'status' => $data['is_active'] ? 'active' : 'inactive',
            ]);

            Log::info('admin_billing_plan_status_updated', [
                'admin_user_id' => $request->user()?->id,
                'billing_plan_id' => $plan->id,
                'plan_code' => $plan->code,
                'old_active' => $oldActive,
                'new_active' => (bool) $plan->is_active,
                'timestamp' => now()->toIso8601String(),
            ]);
        });

        return $this->ok([
            'plan' => $this->serializeAdminPlan($plan->fresh()),
        ]);
    }

    public function adminPreview(Request $request)
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'currency' => ['nullable', 'string', Rule::in(self::ALLOWED_CURRENCIES)],
        ]);

        return $this->ok([
            'preview' => [
                ...$this->paymentFeeCalculationServicio->membershipBreakdown((float) $data['amount']),
                'currency' => strtoupper((string) ($data['currency'] ?? 'USD')),
            ],
        ]);
    }

    private function validateAdminPlanPayload(Request $request, ?Plan $plan = null): array
    {
        $rules = [
            'name' => [$plan ? 'sometimes' : 'required', 'string', 'max:100'],
            'code' => [$plan ? 'sometimes' : 'required', 'string', 'max:100', 'regex:/^[a-z][a-z0-9_]*$/', Rule::unique('plans', 'code')->ignore($plan?->id)],
            'description' => ['nullable', 'string'],
            'amount' => [$plan ? 'sometimes' : 'required', 'numeric', 'gt:0', 'decimal:0,2'],
            'currency' => [$plan ? 'sometimes' : 'required', 'string', Rule::in(self::ALLOWED_CURRENCIES)],
            'billing_cycle' => [$plan ? 'sometimes' : 'required', 'string', Rule::in(self::ALLOWED_BILLING_CYCLES)],
            'billing_type' => ['nullable', 'string', Rule::in(['recurring_access'])],
            'is_active' => ['sometimes', 'boolean'],
        ];

        $data = $request->validate($rules);

        if ($plan && $plan->code === BillingPlanServicio::CLIENT_ACCESS_CODE && array_key_exists('code', $data) && $data['code'] !== $plan->code) {
            abort(422, 'El codigo del plan legacy no se puede cambiar.');
        }

        return $data;
    }

    private function normalizePlanPayload(array $data, ?Plan $plan = null): array
    {
        $amount = array_key_exists('amount', $data) ? round((float) $data['amount'], 2) : (float) ($plan?->amount ?? 0);
        $billingCycle = strtolower((string) ($data['billing_cycle'] ?? $plan?->billing_cycle ?? 'monthly'));
        $isActive = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : (bool) ($plan?->is_active ?? true);

        $payload = [
            ...$data,
            'currency' => strtoupper((string) ($data['currency'] ?? $plan?->currency ?? 'USD')),
            'billing_cycle' => $billingCycle,
            'interval_type' => $billingCycle,
            'billing_type' => $data['billing_type'] ?? $plan?->billing_type ?? 'recurring_access',
            'user_type' => $plan?->user_type ?? 'client',
            'role_target' => $plan?->role_target ?? 'client',
            'is_active' => $isActive,
            'status' => $isActive ? 'active' : 'inactive',
        ];

        if (array_key_exists('code', $payload)) {
            $payload['code'] = strtolower((string) $payload['code']);
            $payload['slug'] = $payload['code'];
        }

        if (array_key_exists('amount', $data)) {
            $payload['amount'] = $amount;
            $payload['price'] = $amount;
            $payload['price_monthly'] = $billingCycle === 'monthly' ? $amount : 0;
            $payload['price_yearly'] = $billingCycle === 'yearly' ? $amount : 0;
        }

        return $payload;
    }

    private function serializeAdminPlan(Plan $plan): array
    {
        $serialized = $this->billingPlanServicio->serialize($plan);

        return [
            ...$serialized,
            'created_at' => $plan->created_at,
            'updated_at' => $plan->updated_at,
            'status' => (bool) $plan->is_active ? 'active' : 'inactive',
            'price' => $plan->price,
            'price_monthly' => $plan->price_monthly,
            'price_yearly' => $plan->price_yearly,
            'preview' => [
                ...$this->paymentFeeCalculationServicio->membershipBreakdown((float) $serialized['amount']),
                'currency' => $serialized['currency'],
            ],
        ];
    }

    private function serializeClientPlan(Plan $plan): array
    {
        $serialized = $this->billingPlanServicio->serialize($plan);

        return [
            'id' => $serialized['id'],
            'code' => $serialized['code'],
            'name' => $serialized['name'],
            'description' => $serialized['description'],
            'amount' => $serialized['amount'],
            'currency' => $serialized['currency'],
            'billing_cycle' => $serialized['billing_cycle'],
            'is_active' => $serialized['is_active'],
            'preview' => $this->clientPricingPreview($plan),
        ];
    }

    private function isClientVisiblePlan(Plan $plan): bool
    {
        return $this->billingPlanServicio->amountForPlan($plan) > 0
            && trim((string) $plan->currency) !== ''
            && in_array($this->billingPlanServicio->billingCycleForPlan($plan), self::ALLOWED_BILLING_CYCLES, true);
    }

    private function clientPricingPreview(Plan $plan): array
    {
        return [
            ...$this->paymentFeeCalculationServicio->membershipBreakdown(
                $this->billingPlanServicio->amountForPlan($plan),
            ),
            'currency' => $plan->currency ?: 'USD',
        ];
    }
}
