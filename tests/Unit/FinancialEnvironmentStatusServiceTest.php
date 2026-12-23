<?php

namespace Tests\Unit;

use App\Servicios\Pagos\FinancialEnvironmentStatusService;
use App\Servicios\Contratos\DocuSignServicio;
use App\Modelos\CharterTestPaymentAuthorization;
use App\Modelos\Usuario;
use App\Servicios\Pagos\CharterDemoPaymentPrincipal;
use App\Servicios\Pagos\FinancialEnvironmentIdentityResolver;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use RuntimeException;
use Tests\TestCase;

class FinancialEnvironmentStatusServiceTest extends TestCase
{
    use DatabaseTransactions;

    public function test_demo_without_a_configured_isolated_database_fails_closed_and_never_returns_credentials(): void
    {
        config([
            'financial_environment.environment' => 'demo',
            'financial_environment.demo_database_connection' => 'demo_missing_for_test',
            'financial_environment.demo_database_name' => 'synthetic_demo',
            'financial_environment.commercial_database_names' => ['production_db'],
            'financial_environment.charter_enabled' => true,
            'financial_environment.empty_legs_enabled' => true,
            'services.stripe.test_secret' => 'sk_test_unit_secret',
            'services.stripe.test_publishable' => 'pk_test_unit_public',
            'services.stripe.test_webhook_secret' => 'whsec_unit_secret',
            'services.stripe.test_webhook_secret_mode' => 'test',
            'charter_payments.test_payments_enabled' => true,
            'empty_legs.test_payments_enabled' => true,
        ]);

        $result = app(FinancialEnvironmentStatusService::class)->status();

        $this->assertSame('demo', $result['environment']);
        $this->assertSame('test', $result['stripe_mode_allowed']);
        $this->assertFalse($result['configuration']['demo_database_isolated']);
        $this->assertFalse($result['configuration']['operational']);
        $this->assertContains('demo_database_identity_configuration_missing', $result['unavailable_reasons']);
        $this->assertStringNotContainsString('sk_test_unit_secret', json_encode($result));
        $this->assertStringNotContainsString('whsec_unit_secret', json_encode($result));
    }

    public function test_invalid_financial_environment_does_not_infer_mode_from_app_env(): void
    {
        config(['financial_environment.environment' => 'staging']);

        $result = app(FinancialEnvironmentStatusService::class)->status();

        $this->assertSame('unknown', $result['environment']);
        $this->assertNull($result['stripe_mode_allowed']);
        $this->assertFalse($result['configuration']['operational']);
        $this->assertContains('financial_environment_invalid', $result['unavailable_reasons']);
    }

    public function test_docusign_api_is_blocked_in_financial_demo_without_network_access(): void
    {
        config(['financial_environment.environment' => 'demo']);
        $service = app(DocuSignServicio::class);

        $this->assertFalse($service->estaConfigurado());
        try {
            $service->crearEnvelopeParaFirmaEmbebida('/not-used.pdf', 'Synthetic Client', 'demo@example.invalid', 'demo-1');
            $this->fail('DEMO must reject DocuSign before creating an API client.');
        } catch (RuntimeException $exception) {
            $this->assertSame('DOCUSIGN_DISABLED_IN_FINANCIAL_DEMO', $exception->getMessage());
        }
    }

    public function test_charter_demo_uses_one_audited_system_principal_without_customer_authorization_rows(): void
    {
        $admin = Usuario::factory()->create(['role' => Usuario::ROLE_ADMIN, 'status' => 'active']);
        $client = Usuario::factory()->create(['role' => Usuario::ROLE_CLIENT, 'status' => 'active']);
        CharterTestPaymentAuthorization::query()->create([
            'user_id' => $admin->id, 'authorized_by' => $admin->id, 'active' => true,
            'reason' => 'verified_demo_environment_system_principal', 'authorized_at' => now(),
        ]);
        config(['financial_environment.environment' => 'demo', 'financial_environment.demo_system_admin_user_id' => $admin->id]);
        $identity = $this->createMock(FinancialEnvironmentIdentityResolver::class);
        $identity->method('demoIdentity')->willReturn(['verified' => true, 'reasons' => []]);
        $this->app->instance(FinancialEnvironmentIdentityResolver::class, $identity);

        $authorization = app(CharterDemoPaymentPrincipal::class)->authorization();

        $this->assertSame($admin->id, $authorization->user_id);
        $this->assertDatabaseMissing('charter_test_payment_authorizations', ['user_id' => $client->id]);
    }
}
