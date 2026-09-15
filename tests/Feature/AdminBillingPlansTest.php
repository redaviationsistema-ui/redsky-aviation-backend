<?php

namespace Tests\Feature;

use App\Modelos\AccessPayment;
use App\Modelos\Plan;
use App\Modelos\TokenApi;
use App\Modelos\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminBillingPlansTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_list_billing_plans(): void
    {
        $plan = $this->createClientAccessPlan();

        $this->withToken($this->adminToken())
            ->getJson('/api/v1/admin/billing-plans')
            ->assertOk()
            ->assertJsonPath('plans.0.id', $plan->id)
            ->assertJsonPath('plans.0.code', 'client_access_one_time')
            ->assertJsonPath('plans.0.amount', 115);
    }

    public function test_client_cannot_list_admin_billing_plans(): void
    {
        $client = Usuario::factory()->create(['role' => Usuario::ROLE_CLIENT, 'status' => 'active']);

        $this->withToken(TokenApi::issue($client, 'client-billing-plan-test'))
            ->getJson('/api/v1/admin/billing-plans')
            ->assertForbidden();
    }

    public function test_admin_can_create_yearly_plan_inactive(): void
    {
        $this->withToken($this->adminToken())
            ->postJson('/api/v1/admin/billing-plans', [
                'name' => 'Membresia Anual',
                'code' => 'client_access_yearly',
                'description' => 'Acceso comercial anual configurable.',
                'amount' => 1000,
                'currency' => 'USD',
                'billing_cycle' => 'yearly',
                'is_active' => false,
            ])
            ->assertCreated()
            ->assertJsonPath('plan.code', 'client_access_yearly')
            ->assertJsonPath('plan.amount', 1000)
            ->assertJsonPath('plan.billing_cycle', 'yearly')
            ->assertJsonPath('plan.is_active', false)
            ->assertJsonPath('plan.preview.total_amount', 1066);

        $this->assertDatabaseHas('plans', [
            'code' => 'client_access_yearly',
            'amount' => 1000,
            'currency' => 'USD',
            'billing_cycle' => 'yearly',
            'billing_type' => 'recurring_access',
            'is_active' => false,
        ]);
    }

    public function test_admin_plan_validation_rejects_bad_payloads(): void
    {
        $token = $this->adminToken();
        $this->createClientAccessPlan();

        $this->withToken($token)
            ->postJson('/api/v1/admin/billing-plans', [
                'name' => 'Duplicado',
                'code' => 'client_access_one_time',
                'amount' => 100,
                'currency' => 'USD',
                'billing_cycle' => 'monthly',
            ])
            ->assertUnprocessable();

        $this->withToken($token)
            ->postJson('/api/v1/admin/billing-plans', [
                'name' => 'Precio malo',
                'code' => 'bad_amount_plan',
                'amount' => -1,
                'currency' => 'USD',
                'billing_cycle' => 'monthly',
            ])
            ->assertUnprocessable();

        $this->withToken($token)
            ->postJson('/api/v1/admin/billing-plans', [
                'name' => 'Ciclo malo',
                'code' => 'bad_cycle_plan',
                'amount' => 100,
                'currency' => 'USD',
                'billing_cycle' => 'weekly',
            ])
            ->assertUnprocessable();
    }

    public function test_price_update_does_not_change_historical_access_payment(): void
    {
        $plan = $this->createClientAccessPlan();
        $user = Usuario::factory()->create(['role' => Usuario::ROLE_CLIENT, 'status' => 'active']);
        $payment = AccessPayment::create([
            'user_id' => $user->id,
            'billing_plan_id' => $plan->id,
            'amount' => 122.59,
            'currency' => 'USD',
            'status' => 'paid',
            'provider' => 'stripe',
            'gateway_response' => [
                'pricing' => [
                    'base_amount' => 115,
                    'stripe_fee' => 4.14,
                    'administrative_fee' => 3.45,
                    'total_amount' => 122.59,
                ],
            ],
        ]);

        $this->withToken($this->adminToken())
            ->patchJson("/api/v1/admin/billing-plans/{$plan->id}", [
                'amount' => 125,
            ])
            ->assertOk()
            ->assertJsonPath('plan.amount', 125);

        $payment->refresh();
        $this->assertSame('122.59', (string) $payment->amount);
        $this->assertSame(115, $payment->gateway_response['pricing']['base_amount']);
    }

    public function test_inactive_plan_cannot_be_used_for_checkout_resolution(): void
    {
        config()->set('services.stripe.secret', 'sk_test_fake');
        config()->set('services.stripe.publishable', 'pk_test_fake');
        $plan = $this->createClientAccessPlan(['is_active' => false, 'status' => 'inactive']);

        $client = Usuario::factory()->create([
            'role' => Usuario::ROLE_CLIENT,
            'status' => 'active',
            'free_quotes_used' => 1,
            'free_quote_limit' => 1,
            'access_status' => 'trial_used',
        ]);

        $this->withToken(TokenApi::issue($client, 'inactive-plan-checkout-test'))
            ->postJson('/api/v1/client/access-payment/create', [
                'contact_email' => $client->email,
                'billing_plan_id' => $plan->id,
            ])
            ->assertUnprocessable();
    }

    private function adminToken(): string
    {
        $admin = Usuario::factory()->create(['role' => Usuario::ROLE_ADMIN, 'status' => 'active']);

        return TokenApi::issue($admin, 'admin-billing-plan-test');
    }

    private function createClientAccessPlan(array $overrides = []): Plan
    {
        return Plan::query()->updateOrCreate(
            ['code' => 'client_access_one_time'],
            [
                'name' => 'Acceso comercial',
                'slug' => 'client-access-one-time',
                'description' => 'Acceso comercial mensual.',
                'price' => 115,
                'price_monthly' => 115,
                'price_yearly' => 0,
                'billing_cycle' => 'monthly',
                'role_target' => 'client',
                'user_type' => 'client',
                'billing_type' => 'recurring_access',
                'amount' => 115,
                'currency' => 'USD',
                'interval_type' => 'monthly',
                'is_active' => true,
                'status' => 'active',
                ...$overrides,
            ],
        );
    }
}
