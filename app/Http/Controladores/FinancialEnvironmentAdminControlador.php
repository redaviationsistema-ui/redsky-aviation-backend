<?php

namespace App\Http\Controladores;

use App\Servicios\Administracion\FinancialPermissionService;
use App\Servicios\Pagos\FinancialEnvironmentStatusService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FinancialEnvironmentAdminControlador extends ControladorBase
{
    public function show(Request $request, FinancialEnvironmentStatusService $status): JsonResponse
    {
        abort_unless(app(FinancialPermissionService::class)->userHas($request->user(), 'financial_permissions.read'),
            403, 'FINANCIAL_PERMISSION_REQUIRED');

        return $this->ok(['financial_environment' => $status->status()]);
    }
}
