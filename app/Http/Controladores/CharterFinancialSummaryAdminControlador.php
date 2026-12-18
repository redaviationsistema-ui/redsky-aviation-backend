<?php

namespace App\Http\Controladores;

use App\Modelos\Reserva;
use App\Servicios\Pagos\CharterFinancialSummaryService;

class CharterFinancialSummaryAdminControlador extends ControladorBase
{
    public function show(Reserva $reservation, CharterFinancialSummaryService $service)
    {
        return $this->ok(['financial_summary' => $service->summarize($reservation)]);
    }
}
