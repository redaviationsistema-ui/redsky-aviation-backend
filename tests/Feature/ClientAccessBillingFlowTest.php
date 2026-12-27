<?php

namespace Tests\Feature;

use App\Http\Controladores\StripeWebhookControlador;
use App\Modelos\AccessPayment;
use App\Modelos\Plan;
use App\Modelos\TokenApi;
use App\Modelos\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use ReflectionMethod;
use Mockery;
use Tests\TestCase;

class ClientAccessBillingFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }

    public function test_paid_checkout_session_activates_client_commercial_access(): void
    {
        $this->seed();

        $user = Usuario::query()->create([
            'name' => 'Cliente Pago',
            'email' => 'cliente.pago@test.dev',
            'password' => Hash::make('password123'),
            'role' => Usuario::ROLE_CLIENT,
            'status' => 'active',
            'access_status' => 'payment_pending',
            'has_paid_access' => false,
            'free_quote_limit' => 1,
            'free_quotes_used' => 1,
        ]);

        $plan = Plan::query()->updateOrCreate(
            ['code' => 'client_access_monthly'],
            [
                'name' => 'Acceso comercial cliente',
                'slug' => 'client-access-monthly',
                'description' => 'Acceso comercial mensual.',
                'amount' => 115,
                'price' => 115,
                'price_monthly' => 115,
                'currency' => 'USD',
                'billing_type' => 'client_access',
                'interval_type' => 'monthly',
                'billing_cycle' => 'monthly',
                'role_target' => 'client',
                'user_type' => 'client',
                'status' => 'active',
                'is_active' => true,
            ],
        );

        $payment = AccessPayment::query()->create([
            'user_id' => $user->id,
            'billing_plan_id' => $plan->id,
            'amount' => 122.59,
            'currency' => 'USD',
            'status' => 'pending',
            'provider' => 'stripe',
            'provider_checkout_id' => 'cs_test_access_paid',
            'billing_period_start' => now()->toDateString(),
            'billing_period_end' => now()->addMonthNoOverflow()->toDateString(),
        ]);

        $session = (object) [
            'id' => 'cs_test_access_paid',
            'customer' => 'cus_test_123',
            'subscription' => 'sub_test_123',
            'payment_status' => 'paid',
            'status' => 'complete',
            'invoice' => 'in_test_123',
            'payment_intent' => 'pi_test_123',
            'amount_total' => 12259,
            'currency' => 'usd',
        ];

        $method = new ReflectionMethod(
            StripeWebhookControlador::class,
            'handleClientAccessSubscriptionCheckoutCompleted',
        );
        $method->setAccessible(true);
        $method->invoke(new StripeWebhookControlador(), $session, [
            'billing_context' => 'client_access_subscription',
            'access_payment_id' => (string) $payment->id,
            'user_id' => (string) $user->id,
            'billing_plan_id' => (string) $plan->id,
        ]);

        $this->assertDatabaseHas('access_payments', [
            'id' => $payment->id,
            'status' => 'paid',
            'provider_checkout_id' => 'cs_test_access_paid',
            'provider_subscription_id' => 'sub_test_123',
            'provider_customer_id' => 'cus_test_123',
        ]);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'access_status' => 'active',
            'has_paid_access' => true,
            'provider_subscription_id' => 'sub_test_123',
            'provider_customer_id' => 'cus_test_123',
            'access_payment_id' => $payment->id,
        ]);
    }

    public function test_create_access_checkout_uses_authenticated_user_email_when_contact_email_is_missing(): void
    {
        $this->seed();
        config()->set('services.stripe.secret', 'sk_test_client_access');
        config()->set('services.stripe.publishable', 'pk_test_client_access');
        config()->set('services.stripe.frontend_url', 'https://frontend.test');

        $user = Usuario::query()->create([
            'name' => 'Cliente Acceso',
            'email' => 'cliente.acceso@gmail.com',
            'password' => Hash::make('password123'),
            'role' => Usuario::ROLE_CLIENT,
            'status' => 'active',
            'access_status' => 'trial_used',
            'has_paid_access' => false,
            'free_quote_limit' => 1,
            'free_quotes_used' => 1,
        ]);

        Plan::query()->updateOrCreate(
            ['code' => 'client_access_monthly'],
            [
                'name' => 'Acceso comercial cliente',
                'slug' => 'client-access-monthly',
                'description' => 'Acceso comercial mensual.',
                'amount' => 115,
                'price' => 115,
                'price_monthly' => 115,
                'currency' => 'USD',
                'billing_type' => 'client_access',
                'interval_type' => 'monthly',
                'billing_cycle' => 'monthly',
                'role_target' => 'client',
                'user_type' => 'client',
                'status' => 'active',
                'is_active' => true,
            ],
        );

        $token = TokenApi::issue($user, 'client-access-checkout-token');

        $sessionAlias = Mockery::mock('alias:Stripe\Checkout\Session');
        $sessionAlias
            ->shouldReceive('create')
            ->once()
            ->with(
                Mockery::on(function (array $payload) use ($user): bool {
                    return ($payload['customer_email'] ?? null) === $user->email;
                }),
                Mockery::on(fn (array $options): bool => str_starts_with((string) ($options['idempotency_key'] ?? ''), 'client-access-checkout:')),
            )
            ->andReturn((object) [
                'id' => 'cs_test_access_create',
                'url' => 'https://checkout.stripe.com/pay/cs_test_access_create',
            ]);

        $this
            ->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/client/access-payment/create', [
                'success_url' => 'https://frontend.test/success',
                'cancel_url' => 'https://frontend.test/cancel',
                'return_url' => 'https://frontend.test/renta/cliente/pago',
            ])
            ->assertCreated()
            ->assertJsonPath('checkout_session_id', 'cs_test_access_create')
            ->assertJsonPath('checkout_url', 'https://checkout.stripe.com/pay/cs_test_access_create');
    }

    public function test_checkout_intent_does_not_return_billing_portal_for_active_access(): void
    {
        $this->seed();
        config()->set('services.stripe.secret', 'sk_test_client_access');
        config()->set('services.stripe.publishable', 'pk_test_client_access');
        config()->set('services.stripe.frontend_url', 'https://frontend.test');

        $user = Usuario::query()->create([
            'name' => 'Cliente Activo',
            'email' => 'cliente.activo@test.dev',
            'password' => Hash::make('password123'),
            'role' => Usuario::ROLE_CLIENT,
            'status' => 'active',
        ]);
        $user->forceFill([
            'access_status' => 'active',
            'has_paid_access' => true,
            'provider_customer_id' => 'cus_test_active',
            'access_expires_at' => now()->addDays(15),
        ])->save();

        $token = TokenApi::issue($user, 'client-access-active-token');

        $this
            ->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/client/access-payment/create', [
                'intent' => 'checkout',
                'success_url' => 'https://frontend.test/success',
                'cancel_url' => 'https://frontend.test/cancel',
                'return_url' => 'https://frontend.test/cliente/perfil',
            ])
            ->assertOk()
            ->assertJsonPath('already_active', true)
            ->assertJsonMissingPath('management_url')
            ->assertJsonMissingPath('checkout_url');
    }

    public function test_checkout_intent_creates_new_checkout_for_expired_access_even_if_user_keeps_paid_flags(): void
    {
        $this->seed();
        config()->set('services.stripe.secret', 'sk_test_client_access');
        config()->set('services.stripe.publishable', 'pk_test_client_access');
        config()->set('services.stripe.frontend_url', 'https://frontend.test');

        $user = Usuario::query()->create([
            'name' => 'Cliente Expirado',
            'email' => 'cliente.expirado@test.dev',
            'password' => Hash::make('password123'),
            'role' => Usuario::ROLE_CLIENT,
            'status' => 'active',
        ]);
        $user->forceFill([
            'access_status' => 'active',
            'has_paid_access' => true,
            'provider_customer_id' => 'cus_test_expired',
            'access_expires_at' => now()->subDay(),
        ])->save();

        Plan::query()->updateOrCreate(
            ['code' => 'client_access_monthly'],
            [
                'name' => 'Acceso comercial cliente',
                'slug' => 'client-access-monthly',
                'description' => 'Acceso comercial mensual.',
                'amount' => 115,
                'price' => 115,
                'price_monthly' => 115,
                'currency' => 'USD',
                'billing_type' => 'client_access',
                'interval_type' => 'monthly',
                'billing_cycle' => 'monthly',
                'role_target' => 'client',
                'user_type' => 'client',
                'status' => 'active',
                'is_active' => true,
            ],
        );

        $token = TokenApi::issue($user, 'client-access-expired-token');

        $sessionAlias = Mockery::mock('alias:Stripe\Checkout\Session');
        $sessionAlias
            ->shouldReceive('create')
            ->once()
            ->with(Mockery::type('array'), Mockery::on(fn (array $options): bool => str_starts_with((string) ($options['idempotency_key'] ?? ''), 'client-access-checkout:')))
            ->andReturn((object) [
                'id' => 'cs_test_access_expired',
                'url' => 'https://checkout.stripe.com/pay/cs_test_access_expired',
            ]);

        $this
            ->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/client/access-payment/create', [
                'intent' => 'checkout',
                'success_url' => 'https://frontend.test/success',
                'cancel_url' => 'https://frontend.test/cancel',
                'return_url' => 'https://frontend.test/cliente/pago',
            ])
            ->assertCreated()
            ->assertJsonMissingPath('already_active')
            ->assertJsonPath('checkout_session_id', 'cs_test_access_expired')
            ->assertJsonPath('checkout_url', 'https://checkout.stripe.com/pay/cs_test_access_expired');
    }

    public function test_me_and_access_status_prioritize_user_access_expiry_as_source_of_truth(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-26 12:00:00', 'America/Mexico_City'));
        $this->seed();

        $user = Usuario::query()->create([
            'name' => 'Cliente Snapshot',
            'email' => 'cliente.snapshot@test.dev',
            'password' => Hash::make('password123'),
            'role' => Usuario::ROLE_CLIENT,
            'status' => 'active',
        ]);
        $user->forceFill([
            'access_status' => 'active',
            'has_paid_access' => true,
            'access_expires_at' => now()->subDay(),
        ])->save();

        $plan = Plan::query()->updateOrCreate(
            ['code' => 'client_access_monthly'],
            [
                'name' => 'Acceso comercial cliente',
                'slug' => 'client-access-monthly',
                'description' => 'Acceso comercial mensual.',
                'amount' => 115,
                'price' => 115,
                'price_monthly' => 115,
                'currency' => 'USD',
                'billing_type' => 'client_access',
                'interval_type' => 'monthly',
                'billing_cycle' => 'monthly',
                'role_target' => 'client',
                'user_type' => 'client',
                'status' => 'active',
                'is_active' => true,
            ],
        );

        $payment = AccessPayment::query()->create([
            'user_id' => $user->id,
            'billing_plan_id' => $plan->id,
            'amount' => 122.59,
            'currency' => 'USD',
            'status' => 'paid',
            'provider' => 'stripe',
            'provider_checkout_id' => 'cs_test_latest_snapshot',
            'billing_period_start' => now()->toDateString(),
            'billing_period_end' => now()->addMonthNoOverflow()->toDateString(),
            'paid_at' => now(),
        ]);

        $token = TokenApi::issue($user, 'client-access-snapshot-token');

        $meResponse = $this
            ->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/auth/me')
            ->assertOk();

        $meResponse
            ->assertJsonPath('access.commercial_access.status', 'expired')
            ->assertJsonPath('access.commercial_access.access_is_expired', true)
            ->assertJsonPath('access.commercial_access.available_actions.can_quote', false)
            ->assertJsonPath('access.commercial_access.latest_payment.id', $payment->id);

        $this->assertStringStartsWith(
            now()->addMonthNoOverflow()->toDateString(),
            (string) data_get($meResponse->json(), 'access.commercial_access.billing_period_end')
        );
        $this->assertStringStartsWith(
            now()->subDay()->toDateString(),
            (string) data_get($meResponse->json(), 'access.commercial_access.access_expires_at')
        );

        $statusResponse = $this
            ->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/client/access-status')
            ->assertOk();

        $statusResponse
            ->assertJsonPath('access.status', 'expired')
            ->assertJsonPath('access.access_is_expired', true)
            ->assertJsonPath('access.available_actions.can_quote', false)
            ->assertJsonPath('access.latest_payment.id', $payment->id);

        $this->assertStringStartsWith(
            now()->addMonthNoOverflow()->toDateString(),
            (string) data_get($statusResponse->json(), 'access.billing_period_end')
        );
    }

    public function test_manage_intent_returns_billing_portal_for_manageable_subscription(): void
    {
        $this->seed();
        config()->set('services.stripe.secret', 'sk_test_client_access');
        config()->set('services.stripe.publishable', 'pk_test_client_access');
        config()->set('services.stripe.frontend_url', 'https://frontend.test');

        $user = Usuario::query()->create([
            'name' => 'Cliente Facturacion',
            'email' => 'cliente.facturacion@test.dev',
            'password' => Hash::make('password123'),
            'role' => Usuario::ROLE_CLIENT,
            'status' => 'active',
        ]);
        $user->forceFill([
            'access_status' => 'past_due',
            'has_paid_access' => true,
            'provider_customer_id' => 'cus_test_manage',
            'grace_period_ends_at' => now()->addDays(3),
        ])->save();

        $token = TokenApi::issue($user, 'client-access-manage-token');

        $portalAlias = Mockery::mock('alias:Stripe\BillingPortal\Session');
        $portalAlias
            ->shouldReceive('create')
            ->once()
            ->with(Mockery::on(function (array $payload) use ($user): bool {
                return ($payload['customer'] ?? null) === $user->provider_customer_id
                    && ($payload['return_url'] ?? null) === 'https://frontend.test/cliente/perfil';
            }))
            ->andReturn((object) [
                'id' => 'bps_test_manage',
                'url' => 'https://billing.stripe.com/session/test_manage',
            ]);

        $this
            ->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/client/access-payment/create', [
                'intent' => 'manage',
                'return_url' => 'https://frontend.test/cliente/perfil',
            ])
            ->assertOk()
            ->assertJsonPath('management_url', 'https://billing.stripe.com/session/test_manage')
            ->assertJsonMissingPath('checkout_url');
    }

    public function test_client_can_list_active_access_plans_and_preview_yearly_pricing(): void
    {
        $this->seed();

        $user = Usuario::query()->create([
            'name' => 'Cliente Planes',
            'email' => 'cliente.planes@test.dev',
            'password' => Hash::make('password123'),
            'role' => Usuario::ROLE_CLIENT,
            'status' => 'active',
        ]);

        $monthly = Plan::query()->updateOrCreate(
            ['code' => 'client_access_one_time'],
            [
                'name' => 'Acceso comercial',
                'slug' => 'client_access_one_time',
                'amount' => 115,
                'price' => 115,
                'price_monthly' => 115,
                'currency' => 'USD',
                'billing_type' => 'recurring_access',
                'interval_type' => 'monthly',
                'billing_cycle' => 'monthly',
                'role_target' => 'client',
                'user_type' => 'client',
                'status' => 'active',
                'is_active' => true,
            ],
        );
        $yearly = Plan::query()->updateOrCreate(
            ['code' => 'client_access_yearly'],
            [
                'name' => 'Membresia Anual',
                'slug' => 'client_access_yearly',
                'amount' => 1000,
                'price' => 1000,
                'price_yearly' => 1000,
                'currency' => 'USD',
                'billing_type' => 'recurring_access',
                'interval_type' => 'yearly',
                'billing_cycle' => 'yearly',
                'role_target' => 'client',
                'user_type' => 'client',
                'status' => 'active',
                'is_active' => true,
            ],
        );
        Plan::query()->create([
            'name' => 'Anual inactivo',
            'code' => 'client_access_yearly_inactive',
            'slug' => 'client_access_yearly_inactive',
            'amount' => 900,
            'currency' => 'USD',
            'billing_type' => 'recurring_access',
            'billing_cycle' => 'yearly',
            'role_target' => 'client',
            'user_type' => 'client',
            'status' => 'inactive',
            'is_active' => false,
        ]);
        Plan::query()->create([
            'name' => 'Proveedor',
            'code' => 'provider_hidden',
            'slug' => 'provider_hidden',
            'amount' => 250,
            'currency' => 'USD',
            'billing_type' => 'aircraft_subscription',
            'billing_cycle' => 'monthly',
            'role_target' => 'provider',
            'user_type' => 'provider',
            'status' => 'active',
            'is_active' => true,
        ]);

        $token = TokenApi::issue($user, 'client-plans-token');

        $this
            ->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/client/billing-plans')
            ->assertOk()
            ->assertJsonCount(2, 'plans')
            ->assertJsonPath('plans.0.id', $monthly->id)
            ->assertJsonPath('plans.1.id', $yearly->id)
            ->assertJsonPath('plans.1.billing_cycle', 'yearly')
            ->assertJsonPath('plans.1.preview.total_amount', 1066);

        $this
            ->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/client/billing-plans/preview', [
                'billing_plan_id' => $yearly->id,
            ])
            ->assertOk()
            ->assertJsonPath('plan.id', $yearly->id)
            ->assertJsonPath('plan.billing_cycle', 'yearly')
            ->assertJsonPath('pricing.base_amount', 1000)
            ->assertJsonPath('pricing.total_amount', 1066);
    }

    public function test_yearly_checkout_uses_plan_cycle_and_does_not_reuse_monthly_pending_payment(): void
    {
        $this->seed();
        config()->set('services.stripe.secret', 'sk_test_client_access');
        config()->set('services.stripe.publishable', 'pk_test_client_access');
        config()->set('services.stripe.frontend_url', 'https://frontend.test');

        $user = Usuario::query()->create([
            'name' => 'Cliente Anual',
            'email' => 'cliente.anual@test.dev',
            'password' => Hash::make('password123'),
            'role' => Usuario::ROLE_CLIENT,
            'status' => 'active',
            'access_status' => 'trial_used',
            'has_paid_access' => false,
            'free_quote_limit' => 1,
            'free_quotes_used' => 1,
        ]);

        $monthly = Plan::query()->updateOrCreate(
            ['code' => 'client_access_one_time'],
            [
                'name' => 'Acceso comercial',
                'slug' => 'client_access_one_time',
                'amount' => 115,
                'price' => 115,
                'price_monthly' => 115,
                'currency' => 'USD',
                'billing_type' => 'recurring_access',
                'interval_type' => 'monthly',
                'billing_cycle' => 'monthly',
                'role_target' => 'client',
                'user_type' => 'client',
                'status' => 'active',
                'is_active' => true,
            ],
        );
        $yearly = Plan::query()->updateOrCreate(
            ['code' => 'client_access_yearly'],
            [
                'name' => 'Membresia Anual',
                'slug' => 'client_access_yearly',
                'amount' => 1200,
                'price' => 1200,
                'price_yearly' => 1200,
                'currency' => 'USD',
                'billing_type' => 'recurring_access',
                'interval_type' => 'yearly',
                'billing_cycle' => 'yearly',
                'role_target' => 'client',
                'user_type' => 'client',
                'status' => 'active',
                'is_active' => true,
            ],
        );

        AccessPayment::query()->create([
            'user_id' => $user->id,
            'billing_plan_id' => $monthly->id,
            'amount' => 122.59,
            'currency' => 'USD',
            'status' => 'pending',
            'provider' => 'stripe',
            'provider_checkout_id' => 'cs_test_monthly_pending',
            'billing_period_start' => now()->toDateString(),
            'billing_period_end' => now()->addMonthNoOverflow()->toDateString(),
        ]);

        $token = TokenApi::issue($user, 'client-yearly-checkout-token');

        $sessionAlias = Mockery::mock('alias:Stripe\Checkout\Session');
        $sessionAlias
            ->shouldReceive('create')
            ->once()
            ->with(
                Mockery::on(function (array $payload) use ($yearly): bool {
                    return data_get($payload, 'line_items.0.price_data.recurring.interval') === 'year'
                        && data_get($payload, 'metadata.billing_plan_id') === (string) $yearly->id
                        && data_get($payload, 'subscription_data.metadata.plan_code') === 'client_access_yearly';
                }),
                Mockery::on(fn (array $options): bool => str_starts_with((string) ($options['idempotency_key'] ?? ''), 'client-access-checkout:')),
            )
            ->andReturn((object) [
                'id' => 'cs_test_access_yearly',
                'url' => 'https://checkout.stripe.com/pay/cs_test_access_yearly',
            ]);

        $this
            ->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/client/access-payment/create', [
                'billing_plan_id' => $yearly->id,
                'plan_code' => 'client_access_yearly',
                'amount' => 1,
                'success_url' => 'https://frontend.test/success',
                'cancel_url' => 'https://frontend.test/cancel',
                'return_url' => 'https://frontend.test/cliente/pago',
            ])
            ->assertCreated()
            ->assertJsonPath('checkout_session_id', 'cs_test_access_yearly');

        $this->assertDatabaseHas('access_payments', [
            'user_id' => $user->id,
            'billing_plan_id' => $yearly->id,
            'amount' => 1279.2,
            'status' => 'pending',
            'provider_checkout_id' => 'cs_test_access_yearly',
        ]);
        $this->assertDatabaseHas('access_payments', [
            'user_id' => $user->id,
            'billing_plan_id' => $monthly->id,
            'provider_checkout_id' => 'cs_test_monthly_pending',
        ]);
    }

    public function test_client_can_view_cancel_and_resume_access_subscription(): void
    {
        $this->seed();
        config()->set('services.stripe.secret', 'sk_test_client_access');
        config()->set('services.stripe.publishable', 'pk_test_client_access');

        $user = Usuario::query()->create([
            'name' => 'Cliente Suscripcion',
            'email' => 'cliente.suscripcion@test.dev',
            'password' => Hash::make('password123'),
            'role' => Usuario::ROLE_CLIENT,
            'status' => 'active',
        ]);
        $user->forceFill([
            'access_status' => 'active',
            'has_paid_access' => true,
            'provider_subscription_id' => 'sub_test_access_lifecycle',
            'provider_customer_id' => 'cus_test_access_lifecycle',
            'access_expires_at' => now()->addMonth()->endOfDay(),
        ])->save();

        $plan = Plan::query()->updateOrCreate(
            ['code' => 'client_access_one_time'],
            [
                'name' => 'Acceso comercial',
                'slug' => 'client_access_one_time',
                'amount' => 115,
                'price' => 115,
                'price_monthly' => 115,
                'currency' => 'USD',
                'billing_type' => 'recurring_access',
                'interval_type' => 'monthly',
                'billing_cycle' => 'monthly',
                'role_target' => 'client',
                'user_type' => 'client',
                'status' => 'active',
                'is_active' => true,
            ],
        );

        AccessPayment::query()->create([
            'user_id' => $user->id,
            'billing_plan_id' => $plan->id,
            'amount' => 122.59,
            'currency' => 'USD',
            'status' => 'paid',
            'provider' => 'stripe',
            'provider_subscription_id' => 'sub_test_access_lifecycle',
            'provider_customer_id' => 'cus_test_access_lifecycle',
            'provider_invoice_id' => 'in_test_initial',
            'billing_period_start' => now()->toDateString(),
            'billing_period_end' => now()->addMonth()->toDateString(),
            'paid_at' => now(),
        ]);

        $token = TokenApi::issue($user, 'client-access-subscription-token');
        $periodStart = now()->timestamp;
        $periodEnd = now()->addMonth()->timestamp;

        $this
            ->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/client/access-subscription')
            ->assertOk()
            ->assertJsonPath('subscription.provider_subscription_id', 'sub_test_access_lifecycle')
            ->assertJsonPath('subscription.auto_renew', true)
            ->assertJsonPath('subscription.actions.can_cancel_renewal', true);

        $subscriptionAlias = Mockery::mock('alias:Stripe\Subscription');
        $subscriptionAlias
            ->shouldReceive('update')
            ->once()
            ->with('sub_test_access_lifecycle', ['cancel_at_period_end' => true])
            ->andReturn((object) [
                'id' => 'sub_test_access_lifecycle',
                'customer' => 'cus_test_access_lifecycle',
                'status' => 'active',
                'cancel_at_period_end' => true,
                'current_period_start' => $periodStart,
                'current_period_end' => $periodEnd,
            ]);
        $subscriptionAlias
            ->shouldReceive('update')
            ->once()
            ->with('sub_test_access_lifecycle', ['cancel_at_period_end' => false])
            ->andReturn((object) [
                'id' => 'sub_test_access_lifecycle',
                'customer' => 'cus_test_access_lifecycle',
                'status' => 'active',
                'cancel_at_period_end' => false,
                'current_period_start' => $periodStart,
                'current_period_end' => $periodEnd,
            ]);

        $this
            ->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/client/access-subscription/cancel')
            ->assertOk()
            ->assertJsonPath('subscription.cancel_at_period_end', true)
            ->assertJsonPath('subscription.auto_renew', false)
            ->assertJsonPath('access.status', 'active');

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'access_status' => 'active',
            'has_paid_access' => true,
            'provider_subscription_id' => 'sub_test_access_lifecycle',
        ]);

        $this
            ->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/client/access-subscription/resume')
            ->assertOk()
            ->assertJsonPath('subscription.cancel_at_period_end', false)
            ->assertJsonPath('subscription.auto_renew', true);
    }

    public function test_invoice_paid_is_idempotent_by_provider_invoice_id(): void
    {
        $this->seed();
        [$user, $plan] = $this->makeBillingUserAndPlan();
        $invoice = $this->makeInvoice('in_test_duplicate_invoice', 'sub_test_duplicate_invoice');
        $metadata = [
            'billing_context' => 'client_access_subscription',
            'user_id' => (string) $user->id,
            'billing_plan_id' => (string) $plan->id,
            'plan_code' => $plan->code,
        ];

        $method = new ReflectionMethod(StripeWebhookControlador::class, 'handleClientAccessSubscriptionInvoicePaid');
        $method->setAccessible(true);
        $controller = new StripeWebhookControlador();
        $method->invoke($controller, $invoice, $metadata);
        $method->invoke($controller, $invoice, $metadata);

        $this->assertSame(
            1,
            AccessPayment::query()->where('provider_invoice_id', 'in_test_duplicate_invoice')->count(),
        );
        $this->assertDatabaseHas('access_payments', [
            'user_id' => $user->id,
            'billing_plan_id' => $plan->id,
            'provider_invoice_id' => 'in_test_duplicate_invoice',
            'status' => 'paid',
        ]);
    }

    public function test_invoice_failed_after_paid_does_not_degrade_terminal_paid_state(): void
    {
        $this->seed();
        [$user, $plan] = $this->makeBillingUserAndPlan();
        $payment = AccessPayment::query()->create([
            'user_id' => $user->id,
            'billing_plan_id' => $plan->id,
            'amount' => 122.59,
            'currency' => 'USD',
            'status' => 'paid',
            'provider' => 'stripe',
            'provider_invoice_id' => 'in_test_out_of_order',
            'provider_subscription_id' => 'sub_test_out_of_order',
            'provider_customer_id' => 'cus_test_out_of_order',
            'billing_period_start' => now()->toDateString(),
            'billing_period_end' => now()->addMonth()->toDateString(),
            'paid_at' => now(),
        ]);

        $method = new ReflectionMethod(StripeWebhookControlador::class, 'handleClientAccessSubscriptionInvoiceFailed');
        $method->setAccessible(true);
        $method->invoke(new StripeWebhookControlador(), $this->makeInvoice('in_test_out_of_order', 'sub_test_out_of_order'), [
            'billing_context' => 'client_access_subscription',
            'user_id' => (string) $user->id,
            'billing_plan_id' => (string) $plan->id,
        ]);

        $this->assertSame('paid', $payment->fresh()->status);
    }

    public function test_checkout_session_expired_cancels_only_non_terminal_pending_payment(): void
    {
        $this->seed();
        [$user, $plan] = $this->makeBillingUserAndPlan();
        $payment = AccessPayment::query()->create([
            'user_id' => $user->id,
            'billing_plan_id' => $plan->id,
            'amount' => 122.59,
            'currency' => 'USD',
            'status' => 'pending',
            'provider' => 'stripe',
            'provider_checkout_id' => 'cs_test_expired_pending',
            'billing_period_start' => now()->toDateString(),
            'billing_period_end' => now()->addMonth()->toDateString(),
        ]);

        $method = new ReflectionMethod(StripeWebhookControlador::class, 'handleCheckoutExpired');
        $method->setAccessible(true);
        $method->invoke(new StripeWebhookControlador(), (object) [
            'id' => 'cs_test_expired_pending',
            'subscription' => null,
            'metadata' => (object) [
                'billing_context' => 'client_access_subscription',
                'user_id' => (string) $user->id,
                'access_payment_id' => (string) $payment->id,
                'billing_plan_id' => (string) $plan->id,
            ],
        ]);

        $this->assertSame('cancelled', $payment->fresh()->status);
    }

    private function makeBillingUserAndPlan(): array
    {
        $user = Usuario::query()->create([
            'name' => 'Cliente Hardening',
            'email' => 'cliente.hardening.'.uniqid().'@test.dev',
            'password' => Hash::make('password123'),
            'role' => Usuario::ROLE_CLIENT,
            'status' => 'active',
            'access_status' => 'payment_pending',
            'has_paid_access' => false,
            'free_quote_limit' => 1,
            'free_quotes_used' => 1,
        ]);

        $plan = Plan::query()->updateOrCreate(
            ['code' => 'client_access_monthly'],
            [
                'name' => 'Acceso comercial cliente',
                'slug' => 'client-access-monthly',
                'description' => 'Acceso comercial mensual.',
                'amount' => 115,
                'price' => 115,
                'price_monthly' => 115,
                'currency' => 'USD',
                'billing_type' => 'client_access',
                'interval_type' => 'monthly',
                'billing_cycle' => 'monthly',
                'role_target' => 'client',
                'user_type' => 'client',
                'status' => 'active',
                'is_active' => true,
            ],
        );

        return [$user, $plan];
    }

    private function makeInvoice(string $invoiceId, string $subscriptionId): object
    {
        return (object) [
            'id' => $invoiceId,
            'subscription' => $subscriptionId,
            'customer' => 'cus_'.$invoiceId,
            'payment_intent' => 'pi_'.$invoiceId,
            'amount_paid' => 12259,
            'amount_due' => 12259,
            'currency' => 'usd',
            'lines' => (object) [
                'data' => [
                    (object) [
                        'period' => (object) [
                            'start' => now()->timestamp,
                            'end' => now()->addMonth()->timestamp,
                        ],
                    ],
                ],
            ],
        ];
    }
}
