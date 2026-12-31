<?php

namespace Tests\Feature;

use App\Modelos\CharterTestPaymentAuthorization;
use App\Modelos\ContratoReserva;
use App\Modelos\Proveedor;
use App\Modelos\Reserva;
use App\Modelos\SolicitudVuelo;
use App\Modelos\TokenApi;
use App\Modelos\Usuario;
use App\Servicios\Pagos\FinancialEnvironmentIdentityResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Support\MocksStripeWebhookVerifier;
use Tests\TestCase;

class CharterTestFixtureAdminApiTest extends TestCase
{
    use RefreshDatabase;
    use MocksStripeWebhookVerifier;

    private function actors(): array
    {
        $admin = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        $client = Usuario::factory()->create(['role' => 'client', 'status' => 'active']);
        CharterTestPaymentAuthorization::query()->create([
            'user_id' => $client->id, 'authorized_by' => $admin->id, 'active' => true,
            'reason' => 'Autorización sintética aprobada', 'authorized_at' => now(),
        ]);
        config(['charter_payments.test_payment_admin_user_ids' => [(int) $admin->id],
            'charter_payments.test_fixtures_enabled' => true]);
        return [$admin, $client];
    }

    private function payload(Usuario $client, string $origin = 'MMMX'): array
    {
        return ['client_id' => $client->id, 'origin' => $origin, 'destination' => 'KORD',
            'departure_at' => now()->addDays(10)->toIso8601String(), 'passengers' => 2,
            'amount_minor' => 250000, 'currency' => 'USD', 'reason' => 'Fixture de integración aprobada'];
    }

    private function postFixture(Usuario $admin, array $payload, string $key = 'fixture-key-0001')
    {
        return $this->withToken(TokenApi::issue($admin))->postJson('/api/v1/admin/charter-test-fixtures', $payload,
            ['Idempotency-Key' => $key]);
    }

    public function test_admin_creates_complete_synthetic_fixture_without_external_or_inventory_effects(): void
    {
        [$admin, $client] = $this->actors();
        $response = $this->postFixture($admin, $this->payload($client))->assertCreated()
            ->assertJsonPath('fixture.payment_mode', 'test')->assertJsonPath('fixture.payment_intent_created', false);
        $reservation = Reserva::query()->with(['flightRequest', 'quote', 'aircraft', 'provider', 'contract'])->findOrFail($response->json('fixture.reservation_id'));
        self::assertTrue($reservation->is_test);
        self::assertTrue($reservation->flightRequest->is_test);
        self::assertTrue($reservation->quote->is_test);
        self::assertTrue($reservation->aircraft->is_test);
        self::assertTrue($reservation->provider->is_test);
        self::assertFalse($reservation->aircraft->is_active ?? false);
        self::assertSame('suspended', $reservation->provider->approval_status);
        self::assertTrue($reservation->contract->is_test);
        self::assertSame('generated', $reservation->contract->status);
        self::assertSame('generated', $reservation->contract->docusign_status);
        self::assertNull($reservation->contract->docusign_envelope_id);
        self::assertNull($reservation->contract->completed_at);
        $this->assertDatabaseMissing('payments', ['reservation_id' => $reservation->id]);
        $this->assertDatabaseMissing('aircraft_availability_blocks', ['reservation_id' => $reservation->id]);
        $this->assertDatabaseHas('audit_logs', ['entity' => 'charter_test_fixture', 'entity_id' => (string) $reservation->id]);
    }

    public function test_verified_demo_fixture_uses_system_principal_without_customer_authorization(): void
    {
        $admin = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        $client = Usuario::factory()->create(['role' => 'client', 'status' => 'active']);
        CharterTestPaymentAuthorization::query()->create([
            'user_id' => $admin->id, 'authorized_by' => $admin->id, 'active' => true,
            'reason' => 'verified_demo_environment_system_principal', 'authorized_at' => now(),
        ]);
        config(['financial_environment.environment' => 'demo', 'financial_environment.demo_system_admin_user_id' => $admin->id,
            'charter_payments.test_payment_admin_user_ids' => [(int) $admin->id], 'charter_payments.test_fixtures_enabled' => true,
            'charter_payments.test_payments_enabled' => true,
            'charter_payments.payment_writes_enabled' => true,
            'services.stripe.test_secret' => 'sk_test_demofixtureonly',
            'services.stripe.test_publishable' => 'pk_test_demofixtureonly',
            'services.stripe.test_webhook_secret' => 'whsec_demo_fixture_only',
            'services.stripe.test_webhook_secret_mode' => 'test']);
        $identity = $this->createMock(FinancialEnvironmentIdentityResolver::class);
        $identity->method('demoIdentity')->willReturn(['verified' => true, 'reasons' => []]);
        $this->app->instance(FinancialEnvironmentIdentityResolver::class, $identity);

        $this->postFixture($admin, $this->payload($client), 'demo-fixture-key-01')->assertCreated()
            ->assertJsonPath('fixture.payment_mode', 'test');
        $this->assertDatabaseMissing('charter_test_payment_authorizations', ['user_id' => $client->id]);
    }

    public function test_demo_fixture_cannot_mark_a_contract_signed_without_docusign(): void
    {
        $admin = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        $client = Usuario::factory()->create(['role' => 'client', 'status' => 'active']);
        CharterTestPaymentAuthorization::query()->create([
            'user_id' => $admin->id, 'authorized_by' => $admin->id, 'active' => true,
            'reason' => 'verified_demo_environment_system_principal', 'authorized_at' => now(),
        ]);
        config(['financial_environment.environment' => 'demo', 'financial_environment.demo_system_admin_user_id' => $admin->id,
            'charter_payments.test_payment_admin_user_ids' => [(int) $admin->id], 'charter_payments.test_fixtures_enabled' => true,
            'charter_payments.test_payments_enabled' => true,
            'charter_payments.payment_writes_enabled' => true,
            'services.stripe.test_secret' => 'sk_test_demofixtureonly',
            'services.stripe.test_publishable' => 'pk_test_demofixtureonly',
            'services.stripe.test_webhook_secret' => 'whsec_demo_fixture_only',
            'services.stripe.test_webhook_secret_mode' => 'test']);
        $identity = $this->createMock(FinancialEnvironmentIdentityResolver::class);
        $identity->method('demoIdentity')->willReturn(['verified' => true, 'reasons' => []]);
        $this->app->instance(FinancialEnvironmentIdentityResolver::class, $identity);

        $response = $this->postFixture($admin, $this->payload($client), 'demo-contract-key-01')->assertCreated();
        $reservation = Reserva::query()->with('contract')->findOrFail($response->json('fixture.reservation_id'));
        $reservation->contract->forceFill(['status' => 'generated', 'docusign_status' => 'created',
            'completed_at' => null, 'signed_at' => null])->save();

        $this->withToken(TokenApi::issue($client))
            ->postJson('/api/v1/cliente/reservas/'.$reservation->id.'/contrato/generar',
                ['accept_demo_terms' => true], ['Idempotency-Key' => 'demo-contract-accept-01'])
            ->assertStatus(409)
            ->assertJsonPath('message', 'CHARTER_TEST_CONTRACT_GENERATION_NOT_IMPLEMENTED');

        $this->assertSame('created', $reservation->contract->fresh()->docusign_status);
        $this->assertNull($reservation->contract->fresh()->completed_at);

        $availability = $this->getJson('/api/v1/cliente/reservas/'.$reservation->id.'/payment-availability');
        self::assertFalse((bool) $availability->json('payments_available'), json_encode($availability->json()));
        $availability->assertOk()->assertJsonPath('payment_mode', 'test')
            ->assertJsonPath('payments_available', false)
            ->assertJsonFragment(['CONTRACT_NOT_COMPLETED']);
    }

    public function test_fixture_replay_is_idempotent_and_changed_payload_conflicts(): void
    {
        [$admin, $client] = $this->actors();
        $payload = $this->payload($client);
        $first = $this->postFixture($admin, $payload)->assertCreated();
        $again = $this->postFixture($admin, $payload)->assertOk()->assertJsonPath('fixture.replayed', true);
        self::assertSame($first->json('fixture.reservation_id'), $again->json('fixture.reservation_id'));
        $payload['amount_minor']++;
        $this->postFixture($admin, $payload)->assertConflict();
        self::assertSame(1, Reserva::query()->where('client_id', $client->id)->where('is_test', true)->count());
    }

    public function test_disabled_generator_and_non_allowlisted_actor_are_rejected(): void
    {
        [$admin, $client] = $this->actors();
        config(['charter_payments.test_fixtures_enabled' => false]);
        $this->postFixture($admin, $this->payload($client))->assertServiceUnavailable();
        config(['charter_payments.test_fixtures_enabled' => true, 'charter_payments.test_payment_admin_user_ids' => []]);
        $this->postFixture($admin, $this->payload($client))->assertForbidden();
        self::assertSame(0, SolicitudVuelo::query()->where('is_test', true)->count());
    }

    public function test_revoked_test_client_cannot_generate_fixture(): void
    {
        [$admin, $client] = $this->actors();
        CharterTestPaymentAuthorization::query()->where('user_id', $client->id)->update(['active' => false, 'revoked_at' => now(), 'revoked_by' => $admin->id]);
        $this->postFixture($admin, $this->payload($client))->assertForbidden();
        self::assertSame(0, SolicitudVuelo::query()->where('is_test', true)->count());
    }

    public function test_audit_failure_rolls_back_all_synthetic_rows(): void
    {
        [$admin, $client] = $this->actors();
        $audit = Mockery::mock(\App\Servicios\Administracion\AdminAuditServicio::class);
        $audit->shouldReceive('record')->once()->andThrow(new \RuntimeException('audit failure'));
        $this->app->instance(\App\Servicios\Administracion\AdminAuditServicio::class, $audit);
        try {
            app(\App\Servicios\Pagos\CharterTestFixtureGenerator::class)->create(
                $admin, $this->payload($client), 'rollback-fixture-key-0001', '127.0.0.1', 'A1 synthetic test',
            );
            self::fail('Expected audit failure.');
        } catch (\RuntimeException $exception) {
            self::assertSame('audit failure', $exception->getMessage());
        }
        self::assertSame(0, SolicitudVuelo::query()->where('is_test', true)->count());
        self::assertSame(0, Reserva::query()->where('is_test', true)->count());
        self::assertSame(0, Proveedor::query()->where('is_test', true)->count());
        self::assertSame(0, ContratoReserva::query()->where('is_test', true)->count());
    }

    #[RunInSeparateProcess]
    public function test_generated_fixture_flows_through_mocked_test_payment_intent_and_webhook(): void
    {
        [$admin, $client] = $this->actors();
        config(['charter_payments.payment_writes_enabled' => true,
            'charter_payments.test_payments_enabled' => true,
            'services.stripe.test_secret' => 'sk_test_fixture_synthetic',
            'services.stripe.test_publishable' => 'pk_test_fixturesynthetic',
            'services.stripe.test_webhook_secret' => 'whsec_fixture_synthetic',
            'services.stripe.test_webhook_secret_mode' => 'test',
            'services.stripe.webhook_secret' => '',
            'services.stripe.webhook_secret_mode' => '']);
        $fixture = $this->postFixture($admin, $this->payload($client))->assertCreated();
        $flightId = (int) $fixture->json('fixture.flight_request_id');
        $reservation = Reserva::query()->with('contract')->findOrFail($fixture->json('fixture.reservation_id'));
        // Fixture state represents a previously verified DocuSign completion;
        // Stripe TEST itself never synthesizes contract evidence.
        $reservation->contract->forceFill([
            'status' => 'completed', 'docusign_status' => 'completed',
            'docusign_envelope_id' => 'env_test_verified_fixture_'.$reservation->id,
            'completed_at' => now(), 'signed_at' => now(),
        ])->save();
        $intentId = 'pi_ctf_'.strtolower(substr((string) $fixture->json('fixture.reservation_code'), -8));

        $intentAlias = Mockery::mock('alias:Stripe\\PaymentIntent');
        $intentAlias->shouldReceive('create')->once()->andReturnUsing(function (array $payload) use ($intentId) {
            return (object) ['id' => $intentId, 'client_secret' => $intentId.'_secret_synthetic', 'livemode' => false,
                'amount' => $payload['amount'], 'currency' => $payload['currency'],
                'metadata' => (object) $payload['metadata']];
        });
        $intentResponse = $this->withToken(TokenApi::issue($client))->postJson('/api/v1/stripe/payment-intent',
            ['flight_request_id' => $flightId]);
        self::assertSame(200, $intentResponse->status(), (string) $intentResponse->getContent());
        $intentResponse->assertJsonPath('payment_mode', 'test');
        $operation = \App\Modelos\CharterPaymentOperation::query()->where('stripe_payment_intent_id', $intentId)->firstOrFail();
        $metadata = (object) $operation->request_payload['metadata'];
        $event = (object) ['id' => 'evt_ctf_'.substr(hash('sha256', $intentId), 0, 12), 'type' => 'payment_intent.succeeded',
            'created' => now()->timestamp, 'livemode' => false, 'data' => (object) ['object' => (object) [
                'id' => $intentId, 'status' => 'succeeded', 'amount' => $operation->amount_minor,
                'amount_received' => $operation->amount_minor, 'currency' => strtolower($operation->currency),
                'livemode' => false, 'metadata' => $metadata,
            ]]];
        $webhookAlias = $this->mockStripeWebhookVerifier();
        $webhookAlias->shouldReceive('constructEvent')->once()->andReturn($event);
        $this->postJson('/api/v1/stripe/webhook', [], ['Stripe-Signature' => 't=1,v1=synthetic'])->assertOk();
        self::assertSame('pending_payment', Reserva::query()->where('id', $fixture->json('fixture.reservation_id'))->value('status'));
        self::assertSame('pending', \App\Modelos\Pago::query()->where('stripe_payment_intent_id', $intentId)->value('status'));
        self::assertSame('test', \App\Modelos\Pago::query()->where('stripe_payment_intent_id', $intentId)->value('stripe_mode'));
        $this->assertDatabaseHas('charter_payment_operations', [
            'stripe_payment_intent_id' => $intentId, 'state' => 'succeeded',
        ]);
        $this->assertDatabaseMissing('commissions', ['reservation_id' => $fixture->json('fixture.reservation_id')]);
        self::assertDatabaseHas('webhook_events', ['event_id' => $event->id, 'stripe_mode' => 'test', 'status' => 'processed']);
    }
}
