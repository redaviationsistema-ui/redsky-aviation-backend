<?php

namespace Tests\Feature;

use App\Modelos\FinancialPermission;
use App\Modelos\TokenApi;
use App\Modelos\Usuario;
use App\Modelos\Proveedor;
use App\Modelos\UserFinancialPermission;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Requires the reviewed financial permission migration in PostgreSQL A1; never migrates. */
class FinancialPermissionAuthorizationA1Test extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        if (! Schema::hasTable('user_financial_permissions') || ! Schema::hasTable('financial_permissions')) {
            $this->markTestSkipped('Run only after the financial permissions migration is authorized and applied in PostgreSQL A1.');
        }
    }

    private function administrator(array $permissions = []): Usuario
    {
        $user = Usuario::factory()->create(['role' => Usuario::ROLE_ADMIN, 'status' => 'active']);
        foreach ($permissions as $code) {
            $permission = FinancialPermission::query()->where('code', $code)->firstOrFail();
            UserFinancialPermission::query()->create([
                'user_id' => $user->id, 'financial_permission_id' => $permission->id,
                'granted_by_user_id' => $user->id, 'reason' => 'A1 test fixture assignment',
                'granted_at' => now(), 'is_active' => true,
            ]);
        }
        return $user;
    }

    public function test_financial_read_requires_exact_active_permission(): void
    {
        $allowed = $this->administrator(['empty_legs.payments.read']);
        $this->withToken(TokenApi::issue($allowed))->getJson('/api/v1/admin/empty-leg-payments')->assertOk();

        $denied = $this->administrator(['empty_legs.refunds.read']);
        config(['empty_legs.financial_admin_user_ids' => [(int) $denied->id]]);
        $this->withToken(TokenApi::issue($denied))->getJson('/api/v1/admin/empty-leg-payments')->assertForbidden();
    }

    public function test_read_permission_and_legacy_allowlist_cannot_authorize_test_or_refund_writes(): void
    {
        $reader = $this->administrator(['empty_legs.test_access.accounts.read', 'empty_legs.test_access.providers.read', 'empty_legs.payments.read']);
        config(['empty_legs.financial_admin_user_ids' => [(int) $reader->id]]);
        $token = TokenApi::issue($reader);

        $this->withToken($token)->postJson('/api/v1/admin/empty-legs/test-access/accounts', [
            'user_id' => 991001, 'reason' => 'Read cannot authorize',
        ])->assertForbidden();
        $this->withToken($token)->postJson('/api/v1/admin/empty-legs/test-access/providers', [
            'provider_id' => 991002, 'reason' => 'Read cannot authorize',
        ])->assertForbidden();
        $this->withToken($token)->postJson('/api/v1/admin/empty-leg-payments/not-a-payment/refunds', [
            'amount_minor' => 1000, 'reason' => 'Read cannot request refund',
        ])->assertForbidden();
    }

    public function test_capabilities_report_separate_read_write_and_permission_management_grants(): void
    {
        $admin = $this->administrator(['empty_legs.payments.read', 'financial_permissions.read', 'financial_permissions.assign']);
        $this->withToken(TokenApi::issue($admin))->getJson('/api/v1/admin/empty-legs/financial-capabilities')
            ->assertOk()
            ->assertJsonPath('capabilities.can_view_payments', true)
            ->assertJsonPath('capabilities.can_view_financials', false)
            ->assertJsonPath('capabilities.can_request_refunds', false)
            ->assertJsonPath('capabilities.can_view_financial_permissions', true)
            ->assertJsonPath('capabilities.can_assign_financial_permissions', true)
            ->assertJsonPath('capabilities.can_revoke_financial_permissions', false)
            ->assertJsonPath('capabilities.can_manage_financial_permissions', false);

        $revoker = $this->administrator(['financial_permissions.read', 'financial_permissions.revoke']);
        $this->withToken(TokenApi::issue($revoker))->getJson('/api/v1/admin/empty-legs/financial-capabilities')
            ->assertOk()->assertJsonPath('capabilities.can_view_financial_permissions', true)
            ->assertJsonPath('capabilities.can_assign_financial_permissions', false)
            ->assertJsonPath('capabilities.can_revoke_financial_permissions', true)
            ->assertJsonPath('capabilities.can_manage_financial_permissions', false);
    }

    public function test_financial_environment_status_is_read_only_and_requires_financial_read_permission(): void
    {
        config([
            'financial_environment.environment' => 'demo',
            'financial_environment.demo_database_connection' => 'demo_missing_for_test',
            'financial_environment.demo_database_name' => 'synthetic_demo',
            'financial_environment.commercial_database_names' => ['production_db'],
            'financial_environment.charter_enabled' => true,
            'financial_environment.empty_legs_enabled' => true,
            'services.stripe.test_secret' => 'sk_test_api_secret',
            'services.stripe.test_publishable' => 'pk_test_api_public',
            'services.stripe.test_webhook_secret' => 'whsec_api_secret',
            'services.stripe.test_webhook_secret_mode' => 'test',
        ]);

        $reader = $this->administrator(['financial_permissions.read']);
        $this->withToken(TokenApi::issue($reader))->getJson('/api/v1/admin/financial-environment')
            ->assertOk()
            ->assertJsonPath('financial_environment.environment', 'demo')
            ->assertJsonPath('financial_environment.stripe_mode_allowed', 'per_booking')
            ->assertJsonPath('financial_environment.availability_by_mode.stripe_test.configured', false)
            ->assertJsonPath('financial_environment.availability_by_mode.stripe_test.empty_legs', false)
            ->assertJsonPath('financial_environment.availability_by_mode.stripe_live.configured', false)
            ->assertJsonPath('financial_environment.configuration.demo_database_isolated', false)
            ->assertJsonPath('financial_environment.configuration.operational', false)
            ->assertJsonPath('financial_environment.availability.charter_payments', false)
            ->assertJsonPath('financial_environment.availability.empty_legs_payments', false)
            ->assertJsonPath('financial_environment.configuration.demo_autonomous_payments_ready', false)
            ->assertJsonPath('financial_environment.configuration.docusign_blocked', true)
            ->assertDontSee('sk_test_api_secret')->assertDontSee('whsec_api_secret');

        $adminWithoutPermission = $this->administrator(['empty_legs.payments.read']);
        $this->withToken(TokenApi::issue($adminWithoutPermission))->getJson('/api/v1/admin/financial-environment')
            ->assertForbidden();
    }

    public function test_provider_commercial_permission_gate_is_off_by_default_and_enforces_exact_grant_when_enabled(): void
    {
        $permission = FinancialPermission::query()->firstOrCreate(['code' => 'providers.directory.read'], [
            'product' => 'providers', 'action' => 'directory.read', 'description' => 'A1 test', 'is_active' => true,
        ]);
        $withoutGrant = $this->administrator();
        config(['provider_admin_permissions.enforcement_enabled' => false]);
        $this->withToken(TokenApi::issue($withoutGrant))->getJson('/api/v1/admin/providers')->assertOk();

        config(['provider_admin_permissions.enforcement_enabled' => true]);
        $this->withToken(TokenApi::issue($withoutGrant))->getJson('/api/v1/admin/providers')->assertForbidden();
        $provider = Proveedor::factory()->create();
        $this->withToken(TokenApi::issue($withoutGrant))->postJson('/api/v1/admin/providers/'.$provider->id.'/approve')->assertForbidden();
        $withGrant = $this->administrator();
        UserFinancialPermission::query()->create([
            'user_id' => $withGrant->id, 'financial_permission_id' => $permission->id,
            'granted_by_user_id' => $withGrant->id, 'reason' => 'A1 test grant', 'granted_at' => now(), 'is_active' => true,
        ]);
        $this->withToken(TokenApi::issue($withGrant))->getJson('/api/v1/admin/providers')->assertOk();
    }

    public function test_administrator_list_is_paginated_and_exposes_only_the_required_fields(): void
    {
        $reader = $this->administrator(['financial_permissions.read']);
        $this->withToken(TokenApi::issue($reader))->getJson('/api/v1/admin/financial-permissions/admins')
            ->assertOk()->assertJsonPath('administrators.data.0.id', $reader->id)
            ->assertJsonMissingPath('administrators.data.0.password')
            ->assertJsonMissingPath('administrators.data.0.access_status');
    }

    public function test_suspended_admin_client_and_provider_cannot_read_financial_data(): void
    {
        $suspended = $this->administrator(['empty_legs.payments.read']);
        $suspended->forceFill(['status' => 'blocked'])->save();
        $this->withToken(TokenApi::issue($suspended))->getJson('/api/v1/admin/empty-leg-payments')->assertUnauthorized();

        foreach ([Usuario::ROLE_CLIENT, Usuario::ROLE_PROVIDER] as $role) {
            $user = Usuario::factory()->create(['role' => $role, 'status' => 'active']);
            $this->withToken(TokenApi::issue($user))->getJson('/api/v1/admin/empty-leg-payments')->assertForbidden();
        }
    }

    public function test_inactive_admin_role_is_denied_even_when_the_user_grant_is_active(): void
    {
        $admin = $this->administrator(['empty_legs.payments.read']);
        \Illuminate\Support\Facades\DB::table('roles')->where('code', Usuario::ROLE_ADMIN)->update(['is_active' => false]);

        $this->withToken(TokenApi::issue($admin))->getJson('/api/v1/admin/empty-leg-payments')->assertForbidden();
    }

    public function test_revocation_takes_effect_without_session_or_permission_cache(): void
    {
        $admin = $this->administrator(['empty_legs.payments.read']);
        $assignment = UserFinancialPermission::query()->where('user_id', $admin->id)->firstOrFail();
        $token = TokenApi::issue($admin);
        $this->withToken($token)->getJson('/api/v1/admin/empty-leg-payments')->assertOk();

        $assignment->forceFill(['is_active' => false, 'revoked_by_user_id' => $admin->id, 'revoked_reason' => 'A1 revoke test', 'revoked_at' => now()])->save();
        $this->withToken($token)->getJson('/api/v1/admin/empty-leg-payments')->assertForbidden();
    }

    public function test_charter_reconciliation_is_not_authorized_by_empty_legs_permission(): void
    {
        $admin = $this->administrator(['empty_legs.payments.reconcile']);
        config(['charter_payments.reconciliation_user_ids' => []]);
        $this->withToken(TokenApi::issue($admin))->postJson('/api/v1/admin/charter-payment-exceptions/1/reconcile')
            ->assertForbidden();
    }

    public function test_assignment_is_audited_and_revocation_preserves_history(): void
    {
        $actor = $this->administrator(['financial_permissions.read', 'financial_permissions.assign', 'financial_permissions.revoke']);
        $target = $this->administrator();
        $token = TokenApi::issue($actor);

        $assigned = $this->withToken($token)->postJson('/api/v1/admin/users/'.$target->id.'/financial-permissions', [
            'permission_code' => 'empty_legs.payments.read', 'reason' => 'A1 approved assignment',
        ])->assertCreated()->json('assignment.id');

        $this->withToken($token)->postJson('/api/v1/admin/users/'.$target->id.'/financial-permissions/empty_legs.payments.read/revoke', [
            'reason' => 'A1 test revocation',
        ])->assertOk()->assertJsonPath('assignment.is_active', false);

        $this->assertDatabaseHas('user_financial_permissions', ['id' => $assigned, 'user_id' => $target->id, 'is_active' => false]);
        $this->withToken($token)->getJson('/api/v1/admin/users/'.$target->id.'/financial-permissions/audit')
            ->assertOk()->assertJsonPath('audit.total', 2);
    }

    public function test_assignment_rejects_self_grant_unknown_permission_and_duplicate(): void
    {
        $actor = $this->administrator(['financial_permissions.read', 'financial_permissions.assign']);
        $token = TokenApi::issue($actor);

        $this->withToken($token)->postJson('/api/v1/admin/users/'.$actor->id.'/financial-permissions', [
            'permission_code' => 'empty_legs.payments.read', 'reason' => 'Self grant should fail',
        ])->assertForbidden();

        $target = $this->administrator();
        $this->withToken($token)->postJson('/api/v1/admin/users/'.$target->id.'/financial-permissions', [
            'permission_code' => 'empty_legs.permission.does_not_exist', 'reason' => 'Unknown permission',
        ])->assertNotFound();

        $payload = ['permission_code' => 'empty_legs.payments.read', 'reason' => 'First permitted grant'];
        $this->withToken($token)->postJson('/api/v1/admin/users/'.$target->id.'/financial-permissions', $payload)->assertCreated();
        $this->withToken($token)->postJson('/api/v1/admin/users/'.$target->id.'/financial-permissions', $payload)->assertStatus(409);
    }

    public function test_postgres_constraint_prevents_two_active_grants_for_same_user_and_permission(): void
    {
        $admin = $this->administrator(['empty_legs.payments.read']);
        $permission = FinancialPermission::query()->where('code', 'empty_legs.payments.read')->firstOrFail();

        try {
            DB::transaction(function () use ($admin, $permission): void {
                UserFinancialPermission::query()->create([
                    'user_id' => $admin->id, 'financial_permission_id' => $permission->id,
                    'granted_by_user_id' => $admin->id, 'reason' => 'Concurrent duplicate invariant',
                    'granted_at' => now(), 'is_active' => true,
                ]);
            });
            $this->fail('The PostgreSQL partial unique index should reject a second active grant.');
        } catch (QueryException) {
            $this->assertSame(1, UserFinancialPermission::query()->where('user_id', $admin->id)
                ->where('financial_permission_id', $permission->id)->where('is_active', true)->count());
        }
    }
}
