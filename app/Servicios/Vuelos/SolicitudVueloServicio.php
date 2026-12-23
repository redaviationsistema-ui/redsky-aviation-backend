<?php

namespace App\Servicios\Vuelos;

use App\Modelos\SolicitudVuelo;
use App\Modelos\Usuario;

class SolicitudVueloServicio
{
    public function create(Usuario $client, array $data): SolicitudVuelo
    {
        $request = SolicitudVuelo::create($data + ['client_id' => $client->id, 'status' => 'pending']);
        app(\App\Servicios\Pagos\FinancialEnvironmentScopeService::class)->markDemoRecord($request);

        return $request;
    }
}
