<?php

namespace App\Http\Controladores;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Servicios\Administracion\FinancialPermissionService;

class EmptyLegCapabilitiesControlador extends ControladorBase
{
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $permissions = app(FinancialPermissionService::class);
        $has = fn (string $code): bool => $permissions->userHas($user, $code);
        $writesEnabled = ! app()->environment('production') && (bool) config('empty_legs.payments_enabled', false);
        $writesAvailable = $writesEnabled && collect([
            'empty_legs.refunds.create', 'empty_legs.payments.reconcile',
            'empty_legs.refunds.reconcile', 'empty_legs.exceptions.resolve',
        ])->contains(fn (string $code): bool => $has($code));
        $charterAllowed = collect(config('charter_payments.financial_admin_user_ids', []))
            ->map(fn ($id) => (int) $id)->contains((int) $user->id);

        return $this->ok(['capabilities' => [
            'can_view_financials' => $has('empty_legs.financial_reports.read'),
            'can_view_payments' => $has('empty_legs.payments.read'),
            'can_view_refunds' => $has('empty_legs.refunds.read'),
            'can_view_exceptions' => $has('empty_legs.exceptions.read'),
            'can_view_test_accounts' => $has('empty_legs.test_access.accounts.read'),
            'can_authorize_test_accounts' => $has('empty_legs.test_access.accounts.authorize'),
            'can_revoke_test_accounts' => $has('empty_legs.test_access.accounts.revoke'),
            'can_view_test_providers' => $has('empty_legs.test_access.providers.read'),
            'can_authorize_test_providers' => $has('empty_legs.test_access.providers.authorize'),
            'can_revoke_test_providers' => $has('empty_legs.test_access.providers.revoke'),
            'can_view_test_access_audit' => $has('empty_legs.test_access.audit.read'),
            'can_request_refunds' => $writesEnabled && $has('empty_legs.refunds.create'),
            'can_reconcile_payments' => $writesEnabled && $has('empty_legs.payments.reconcile'),
            'can_reconcile_refunds' => $writesEnabled && $has('empty_legs.refunds.reconcile'),
            'can_resolve_exceptions' => $writesEnabled && $has('empty_legs.exceptions.resolve'),
            // Independent persisted grants. The legacy aggregate remains read + assign only;
            // it never authorizes revocation.
            'can_view_financial_permissions' => $has('financial_permissions.read'),
            'can_assign_financial_permissions' => $has('financial_permissions.assign'),
            'can_revoke_financial_permissions' => $has('financial_permissions.revoke'),
            'can_manage_financial_permissions' => $has('financial_permissions.read') && $has('financial_permissions.assign'),
            'can_view_charter_exceptions' => $charterAllowed,
        ], 'availability' => [
            'financial_writes' => $writesAvailable ? 'available_by_backend_configuration_and_permission' : 'disabled_or_not_authorized',
            'production_financial_writes_enabled' => false,
        ]]);
    }
}
