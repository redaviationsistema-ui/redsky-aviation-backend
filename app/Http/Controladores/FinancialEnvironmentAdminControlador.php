<?php

namespace App\Http\Controladores;

use App\Servicios\Administracion\FinancialPermissionService;
use App\Servicios\Administracion\FinancialEnvironmentService;
use App\Servicios\Pagos\FinancialEnvironmentStatusService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FinancialEnvironmentAdminControlador extends ControladorBase
{
    public function show(Request $request, FinancialEnvironmentStatusService $status,
        FinancialEnvironmentService $perMode): JsonResponse
    {
        abort_unless(app(FinancialPermissionService::class)->userHas($request->user(), 'financial_permissions.read'),
            403, 'FINANCIAL_PERMISSION_REQUIRED');

        $result = $status->status();
        $independentModes = $perMode->status();
        $result['stripe_mode_allowed'] = 'per_booking';
        $result['availability_by_mode'] = $independentModes['availability'];
        $result['mode_configuration'] = $independentModes['configuration'];
        $result['unavailable_reasons_by_mode'] = $independentModes['unavailable_reasons'];

        return $this->ok(['financial_environment' => $result]);
    }
}
