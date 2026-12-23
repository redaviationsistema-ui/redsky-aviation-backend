<?php

namespace App\Servicios\Pagos;

use App\Modelos\CharterTestPaymentAuthorization;
use App\Modelos\Usuario;

/** One audited test-payment principal for the isolated DEMO service. */
class CharterDemoPaymentPrincipal
{
    public function authorization(): CharterTestPaymentAuthorization
    {
        app(FinancialEnvironmentIdentityResolver::class)->assertDemoIdentity();
        $userId = (int) config('financial_environment.demo_system_admin_user_id', 0);
        abort_unless($userId > 0, 503, 'CHARTER_DEMO_SYSTEM_PRINCIPAL_NOT_CONFIGURED');
        $admin = Usuario::query()->whereKey($userId)->where('status', 'active')->first();
        abort_unless($admin && $admin->hasRole(Usuario::ROLE_ADMIN), 503, 'CHARTER_DEMO_SYSTEM_PRINCIPAL_INVALID');

        $authorization = CharterTestPaymentAuthorization::query()->where('user_id', $userId)
            ->where('active', true)->whereNull('revoked_at')->first();
        abort_unless($authorization
            && (int) $authorization->authorized_by === $userId
            && $authorization->reason === 'verified_demo_environment_system_principal',
            503, 'CHARTER_DEMO_SYSTEM_AUTHORIZATION_NOT_READY');

        return $authorization;
    }
}
