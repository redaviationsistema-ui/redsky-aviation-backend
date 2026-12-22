<?php

namespace App\Http\Intermediarios;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireCharterFinancialPermission
{
    public function handle(Request $request, Closure $next, ?string $permission = null): Response
    {
        $userId = (int) ($request->user()?->id ?? 0);
        $user = $request->user();
        $activeAdminRole = $user && $user->status === 'active' && $user->roles()
            ->where('roles.code', \App\Modelos\Usuario::ROLE_ADMIN)->where('roles.is_active', true)->exists();
        abort_unless($userId > 0 && $activeAdminRole, 403, 'charter_financial_admin_required');
        $configuredIds = $permission
            ? config('charter_payments.'.$permission.'_user_ids', [])
            : config('charter_payments.financial_admin_user_ids', []);
        if ($permission && in_array($permission, ['manual_payment', 'evidence', 'contract_document'], true)
            && $configuredIds === []) {
            $configuredIds = config('charter_payments.financial_admin_user_ids', []);
        }
        $allowed = collect($configuredIds)
            ->map(fn ($id) => (int) $id)->filter()->contains($userId);

        abort_unless($userId > 0 && $allowed, 403, 'charter_financial_permission_required');

        return $next($request);
    }
}
