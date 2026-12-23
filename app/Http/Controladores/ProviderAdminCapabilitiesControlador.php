<?php

namespace App\Http\Controladores;

use App\Modelos\Usuario;
use App\Servicios\Administracion\FinancialPermissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProviderAdminCapabilitiesControlador extends ControladorBase
{
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof Usuario && $user->status === 'active' && $user->hasRole(Usuario::ROLE_ADMIN), 403);
        $permissions = app(FinancialPermissionService::class);
        $has = fn (string $code): bool => ! config('provider_admin_permissions.enforcement_enabled') || $permissions->userHas($user, $code);

        return $this->ok(['capabilities' => [
            'enforcement_enabled' => (bool) config('provider_admin_permissions.enforcement_enabled'),
            'can_read_directory' => $has('providers.directory.read'),
            'can_read_detail' => $has('providers.detail.read'),
            'can_approve' => $has('providers.approve'),
            'can_request_changes' => $has('providers.request_changes'),
            'can_reject' => $has('providers.reject'),
            'can_suspend' => $has('providers.suspend'),
            'can_read_audit' => $has('providers.audit.read'),
        ]]);
    }
}
