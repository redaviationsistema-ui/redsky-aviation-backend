<?php

namespace App\Http\Intermediarios;

use App\Modelos\Usuario;
use App\Servicios\Administracion\FinancialPermissionService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireProviderAdminPermission
{
    public function __construct(private readonly FinancialPermissionService $permissions) {}

    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();
        abort_unless($user instanceof Usuario && $user->status === 'active' && $user->hasRole(Usuario::ROLE_ADMIN), 403);

        // Rollout gate stays off by default to preserve current admin access until grants are planned.
        if ((bool) config('provider_admin_permissions.enforcement_enabled', false)) {
            abort_unless($this->permissions->userHas($user, $permission), 403, 'provider_admin_permission_required');
        }

        return $next($request);
    }
}
