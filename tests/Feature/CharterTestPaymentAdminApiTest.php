<?php

namespace Tests\Feature;

use App\Modelos\CharterTestPaymentAuthorization;
use App\Modelos\TokenApi;
use App\Modelos\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CharterTestPaymentAdminApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_allowlisted_admin_can_authorize_and_revoke_a_client_with_audit_entries(): void
    {
        $admin = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        $client = Usuario::factory()->create(['role' => 'client', 'status' => 'active']);
        config(['charter_payments.test_payment_admin_user_ids' => [$admin->id]]);

        $this->withToken(TokenApi::issue($admin))->putJson('/api/v1/admin/charter-test-payment-authorizations/'.$client->id,
            ['reason' => 'Cuenta sintética de integración'])->assertCreated()
            ->assertJsonPath('authorization.user_id', $client->id)->assertJsonPath('authorization.active', true);
        $authorization = CharterTestPaymentAuthorization::query()->where('user_id', $client->id)->firstOrFail();
        self::assertSame((int) $admin->id, (int) $authorization->authorized_by);

        $this->withToken(TokenApi::issue($admin))->deleteJson('/api/v1/admin/charter-test-payment-authorizations/'.$client->id,
            ['reason' => 'Fin de ejecución autorizada'])->assertOk()->assertJsonPath('authorization.active', false);
        self::assertFalse($authorization->fresh()->active);
        self::assertSame((int) $admin->id, (int) $authorization->fresh()->revoked_by);
        $this->assertDatabaseHas('audit_logs', ['entity' => 'charter_test_payment_authorization', 'entity_id' => (string) $authorization->id]);
    }

    public function test_non_allowlisted_admin_and_client_cannot_manage_authorizations(): void
    {
        $admin = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        $client = Usuario::factory()->create(['role' => 'client', 'status' => 'active']);
        $target = Usuario::factory()->create(['role' => 'client', 'status' => 'active']);
        config(['charter_payments.test_payment_admin_user_ids' => []]);
        $this->withToken(TokenApi::issue($admin))->putJson('/api/v1/admin/charter-test-payment-authorizations/'.$target->id,
            ['reason' => 'No debe autorizar'])->assertForbidden();
        $this->withToken(TokenApi::issue($client))->putJson('/api/v1/admin/charter-test-payment-authorizations/'.$target->id,
            ['reason' => 'No debe autorizar'])->assertForbidden();
        $this->assertDatabaseMissing('charter_test_payment_authorizations', ['user_id' => $target->id]);
    }

    public function test_client_cannot_authorize_itself_even_when_an_administrator_endpoint_is_called(): void
    {
        $client = Usuario::factory()->create(['role' => 'client', 'status' => 'active']);
        $admin = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        config(['charter_payments.test_payment_admin_user_ids' => [$admin->id]]);
        $this->withToken(TokenApi::issue($client))->putJson('/api/v1/admin/charter-test-payment-authorizations/'.$client->id,
            ['reason' => 'Intento de auto autorización'])->assertForbidden();
        $this->assertDatabaseMissing('charter_test_payment_authorizations', ['user_id' => $client->id]);
    }

    public function test_provider_cannot_manage_test_account_allowlist(): void
    {
        $provider = Usuario::factory()->create(['role' => 'provider', 'status' => 'active']);
        $client = Usuario::factory()->create(['role' => 'client', 'status' => 'active']);
        config(['charter_payments.test_payment_admin_user_ids' => [$provider->id]]);
        $this->withToken(TokenApi::issue($provider))->putJson('/api/v1/admin/charter-test-payment-authorizations/'.$client->id,
            ['reason' => 'Proveedor no autorizado'])->assertForbidden();
        $this->assertDatabaseMissing('charter_test_payment_authorizations', ['user_id' => $client->id]);
    }

    public function test_repeated_authorization_and_revocation_are_idempotent_and_reauthorization_uses_same_row(): void
    {
        $admin = Usuario::factory()->create(['role' => 'admin', 'status' => 'active']);
        $client = Usuario::factory()->create(['role' => 'client', 'status' => 'active']);
        config(['charter_payments.test_payment_admin_user_ids' => [$admin->id]]);
        $path = '/api/v1/admin/charter-test-payment-authorizations/'.$client->id;
        $this->withToken(TokenApi::issue($admin))->putJson($path, ['reason' => 'Autorización sintética'])->assertCreated();
        $authorizationId = (int) CharterTestPaymentAuthorization::query()->where('user_id', $client->id)->value('id');
        $this->withToken(TokenApi::issue($admin))->putJson($path, ['reason' => 'Confirmación de autorización'])->assertOk();
        $this->withToken(TokenApi::issue($admin))->deleteJson($path, ['reason' => 'Revocación de prueba'])->assertOk();
        $this->withToken(TokenApi::issue($admin))->deleteJson($path, ['reason' => 'Revocación repetida'])->assertOk();
        $this->withToken(TokenApi::issue($admin))->putJson($path, ['reason' => 'Reautorización aprobada'])->assertOk();
        self::assertSame($authorizationId, (int) CharterTestPaymentAuthorization::query()->where('user_id', $client->id)->value('id'));
        self::assertTrue(CharterTestPaymentAuthorization::query()->where('user_id', $client->id)->value('active'));
    }
}
