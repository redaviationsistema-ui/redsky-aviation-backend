<?php

namespace Tests\Unit;

use App\Modelos\Usuario;
use App\Servicios\Administracion\FinancialPermissionService;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FinancialPermissionServiceTest extends TestCase
{
    public function test_missing_permission_schema_denies_without_legacy_fallback(): void
    {
        Schema::shouldReceive('hasTable')->once()->with('financial_permissions')->andReturn(false);

        $user = new Usuario;
        $user->status = 'active';
        config(['empty_legs.financial_admin_user_ids' => [123]]);

        $this->assertFalse(app(FinancialPermissionService::class)->userHas($user, 'empty_legs.payments.read'));
    }
}
