<?php

namespace App\Http\Intermediarios;

use App\Modelos\Usuario;
use App\Servicios\Administracion\FinancialPermissionService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequirePersistedFinancialPermission
{
    public function __construct(private readonly FinancialPermissionService $permissions) {}

    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();
        abort_unless($user instanceof Usuario, 401);
        $this->permissions->assertSchemaReady();
        abort_unless($user->status === 'active' && $user->hasRole(Usuario::ROLE_ADMIN), 403, 'financial_permission_admin_required');
        abort_unless($this->permissions->userHas($user, $permission), 403, 'financial_permission_required');

        return $next($request);
    }
}
