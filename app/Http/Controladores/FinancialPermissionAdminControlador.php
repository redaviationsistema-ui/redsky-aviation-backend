<?php

namespace App\Http\Controladores;

use App\Modelos\Usuario;
use App\Servicios\Administracion\FinancialPermissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FinancialPermissionAdminControlador extends ControladorBase
{
    public function __construct(private readonly FinancialPermissionService $service) {}

    public function catalog(): JsonResponse
    {
        return $this->ok(['permissions' => $this->service->catalog()]);
    }

    public function administrators(): JsonResponse
    {
        $administrators = Usuario::query()->select(['id', 'name', 'email', 'role', 'status'])
            ->whereHas('roles', fn ($query) => $query->where('roles.code', Usuario::ROLE_ADMIN)->where('roles.is_active', true))
            ->orderBy('name')->orderBy('id')->paginate(50);

        return $this->ok(['administrators' => $administrators]);
    }

    public function forUser(int $user): JsonResponse
    {
        $target = Usuario::query()->findOrFail($user);
        return $this->ok(['user_id' => (int) $target->id, 'assignments' => $this->service->forUser($target)]);
    }

    public function assign(Request $request, int $user): JsonResponse
    {
        $data = $request->validate([
            'permission_code' => ['required', 'string', 'max:120'],
            'reason' => ['required', 'string', 'min:8', 'max:500'],
        ]);
        $target = Usuario::query()->findOrFail($user);
        $assignment = $this->service->grant(
            $request->user(), $target, $data['permission_code'], trim($data['reason']),
            $request->ip(), $request->userAgent(), $request->header('X-Request-Id'),
        );

        return $this->ok(['assignment' => $assignment], 201);
    }

    public function revoke(Request $request, int $user, string $permission): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:8', 'max:500']]);
        $target = Usuario::query()->findOrFail($user);
        $assignment = $target->id
            ? \App\Modelos\UserFinancialPermission::query()->where('user_id', $target->id)->where('is_active', true)
                ->whereHas('permission', fn ($query) => $query->where('code', $permission))->value('id')
            : null;
        abort_unless($assignment, 404, 'financial_permission_assignment_not_found');
        $revoked = $this->service->revoke(
            $request->user(), $target, (int) $assignment, trim($data['reason']),
            $request->ip(), $request->userAgent(), $request->header('X-Request-Id'),
        );

        return $this->ok(['assignment' => $revoked]);
    }

    public function audit(int $user): JsonResponse
    {
        $target = Usuario::query()->findOrFail($user);
        return $this->ok(['user_id' => (int) $target->id, 'audit' => $this->service->auditForUser($target)]);
    }
}
