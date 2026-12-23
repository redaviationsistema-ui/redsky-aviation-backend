<?php

namespace App\Http\Controladores;

use App\Servicios\Administracion\FinancialEnvironmentService;
use Illuminate\Http\JsonResponse;

class FinancialEnvironmentAdminControlador extends ControladorBase
{
    public function show(FinancialEnvironmentService $service): JsonResponse
    {
        return $this->ok(['financial_environment' => $service->status()]);
    }
}
