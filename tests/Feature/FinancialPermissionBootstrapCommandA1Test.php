<?php

namespace Tests\Feature;

use App\Modelos\Usuario;
use App\Modelos\UserFinancialPermission;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** PostgreSQL A1 only; command effects and audit rows are rolled back per test. */
class FinancialPermissionBootstrapCommandA1Test extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        if (! Schema::hasTable('financial_permissions') || ! Schema::hasTable('user_financial_permissions')) {
            $this->markTestSkipped('Apply the authorized financial permissions migration in PostgreSQL A1 first.');
        }
    }

    public function test_bootstrap_requires_interactive_confirmation_and_audits_exact_admin_grants(): void
    {
        $admin = Usuario::factory()->create(['role' => Usuario::ROLE_ADMIN, 'status' => 'active']);

        $this->artisan('financial-permissions:bootstrap-admin', [
            'user_id' => $admin->id, '--reason' => 'A1 controlled bootstrap fixture',
        ])->expectsConfirmation("Confirm bootstrap for user {$admin->id} ({$admin->email})?", 'yes')->assertExitCode(0);

        $this->assertSame(3, UserFinancialPermission::query()->where('user_id', $admin->id)->where('is_active', true)->count());
        $this->assertSame(3, \App\Modelos\RegistroAuditoria::query()->where('module', 'financial_permissions')
            ->where('metadata->target_user_id', $admin->id)->count());
    }

    public function test_bootstrap_rejects_non_admin_suspended_account_and_missing_reason(): void
    {
        $client = Usuario::factory()->create(['role' => Usuario::ROLE_CLIENT, 'status' => 'active']);
        $this->artisan('financial-permissions:bootstrap-admin', [
            'user_id' => $client->id, '--reason' => 'A1 invalid bootstrap fixture',
        ])->assertExitCode(1);

        $suspended = Usuario::factory()->create(['role' => Usuario::ROLE_ADMIN, 'status' => 'blocked']);
        $this->artisan('financial-permissions:bootstrap-admin', [
            'user_id' => $suspended->id, '--reason' => 'A1 suspended bootstrap fixture',
        ])->assertExitCode(1);

        $active = Usuario::factory()->create(['role' => Usuario::ROLE_ADMIN, 'status' => 'active']);
        $this->artisan('financial-permissions:bootstrap-admin', ['user_id' => $active->id])->assertExitCode(1);
        $this->artisan('financial-permissions:bootstrap-admin', [
            'user_id' => $active->id, '--reason' => 'A1 noninteractive fixture', '--no-interaction' => true,
        ])->assertExitCode(1);
        $this->assertSame(0, UserFinancialPermission::query()->count());
    }

    public function test_bootstrap_cannot_be_repeated_after_first_admin_is_initialized(): void
    {
        $admin = Usuario::factory()->create(['role' => Usuario::ROLE_ADMIN, 'status' => 'active']);
        $service = app(\App\Servicios\Administracion\FinancialPermissionService::class);
        $service->bootstrapGrant($admin, $admin, 'A1 controlled bootstrap fixture');

        try {
            $service->bootstrapGrant($admin, $admin, 'A1 repeated bootstrap fixture');
            $this->fail('A second bootstrap must be rejected.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
            $this->assertSame(3, UserFinancialPermission::query()->where('user_id', $admin->id)->where('is_active', true)->count());
        }
    }
}
