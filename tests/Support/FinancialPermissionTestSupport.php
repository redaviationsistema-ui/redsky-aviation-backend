<?php

namespace Tests\Support;

use App\Modelos\FinancialPermission;
use App\Modelos\Usuario;
use App\Modelos\UserFinancialPermission;
use Illuminate\Support\Facades\Schema;

trait FinancialPermissionTestSupport
{
    protected function grantFinancialPermissions(Usuario $admin, array $codes): void
    {
        if (! Schema::hasTable('financial_permissions') || ! Schema::hasTable('user_financial_permissions')) return;
        foreach (array_unique($codes) as $code) {
            $permission = FinancialPermission::query()->where('code', $code)->firstOrFail();
            UserFinancialPermission::query()->create([
                'user_id' => $admin->id, 'financial_permission_id' => $permission->id,
                'granted_by_user_id' => $admin->id, 'reason' => 'Financial permission feature test fixture',
                'granted_at' => now(), 'is_active' => true,
            ]);
        }
    }

    protected function grantAllEmptyLegPermissions(Usuario $admin): void
    {
        $codes = FinancialPermission::query()->where('product', 'empty_legs')->pluck('code')->all();
        $this->grantFinancialPermissions($admin, $codes);
    }
}
